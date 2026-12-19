<?php

declare(strict_types=1);

/**
 * This file is part of MadelineProto.
 * MadelineProto is free software: you can redistribute it and/or modify it under the terms of the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.
 * MadelineProto is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU Affero General Public License for more details.
 * You should have received a copy of the GNU General Public License along with MadelineProto.
 * If not, see <http://www.gnu.org/licenses/>.
 *
 * @author    Daniil Gentili <daniil@daniil.it>
 * @copyright 2016-2025 Daniil Gentili <daniil@daniil.it>
 * @license   https://opensource.org/licenses/AGPL-3.0 AGPLv3
 * @link https://docs.madelineproto.xyz MadelineProto documentation
 */

namespace danog\MadelineProto\Test;

use danog\AsyncOrm\DbArrayBuilder;
use danog\AsyncOrm\KeyType;
use danog\AsyncOrm\Serializer\Json;
use danog\AsyncOrm\Settings\SqliteSettings;
use danog\AsyncOrm\ValueType;
use danog\MadelineProto\APIWrapper;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\MTProtoTools\MinDatabase;
use danog\MadelineProto\MTProtoTools\PeerDatabase;
use danog\MadelineProto\MTProtoTools\ReferenceDatabase;
use danog\MadelineProto\SessionPaths;
use danog\MadelineProto\Settings;
use danog\MadelineProto\Settings\Database\SerializerType;
use danog\MadelineProto\Settings\Database\Sqlite;
use danog\MadelineProto\Settings\Logger as LoggerSettings;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * Stands for the session saved in the session row: counts its unserializations.
 *
 * @internal
 */
final class SessionDatabaseSwitchTestSession
{
    public static int $unserialized = 0;
    public function __wakeup(): void
    {
        self::$unserialized++;
    }
}

/**
 * When the database settings change (or the table prefix, at login), initDb() moves the data arrays: the session row
 * must not be moved with them (reading it to copy it unserialized a second copy of the running instance). The next
 * save writes it to the new location, and the row the session file pointed to before is deleted once the session
 * file points to the new one.
 *
 * @internal
 */
final class SessionDatabaseSwitchTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/madeline-session-db-switch-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        SessionDatabaseSwitchTestSession::$unserialized = 0;
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function client(Settings $settings): MTProto
    {
        $API = (new ReflectionClass(MTProto::class))->newInstanceWithoutConstructor();
        $API->logger = new Logger((new LoggerSettings)->setType(Logger::ECHO_LOGGER)->setLevel(Logger::FATAL_ERROR));
        $API->wrapper = new APIWrapper(new SessionPaths($this->dir.'/session.madeline'));
        (new ReflectionProperty($API, 'settings'))->setValue($API, $settings);
        (new ReflectionProperty($API, 'secretChats'))->setValue($API, []);
        $API->peerDatabase = new PeerDatabase($API);
        $API->minDatabase = new MinDatabase($API);
        $API->referenceDatabase = new ReferenceDatabase($API);
        return $API;
    }

    private function sqlite(string $name): Sqlite
    {
        return (new Sqlite)->setPath("{$this->dir}/$name.sqlite");
    }

    /**
     * Save the session as APIWrapper::serialize() does.
     */
    private function save(MTProto $API): void
    {
        $session = $API->wrapper->getSession();
        $saved = $API->serializeSession(new SessionDatabaseSwitchTestSession);
        $session->serialize($saved, $session->getSessionPath());
        $API->sessionSaved($saved instanceof DbArrayBuilder ? $saved : null);
    }

    /**
     * The session the session file points to.
     */
    private function load(MTProto $API): object
    {
        $location = $API->wrapper->getSession()->unserialize();
        $this->assertInstanceOf(DbArrayBuilder::class, $location);
        $session = $location->build()->get('data');
        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, $session);
        return $session;
    }

    private static function row(Sqlite $db, string $table): mixed
    {
        return MTProto::sessionRow($table, $db->getOrmSettings())->build()->get('data');
    }

    private function loggedIn(Settings $settings): MTProto
    {
        $API = $this->client($settings);
        $API->authorization = ['user' => ['_' => 'user', 'id' => 1, 'self' => true, 'bot' => false]];
        $API->initDb();
        return $API;
    }

    public function testSwitchToAnotherDatabase(): void
    {
        $settings = new Settings;
        $settings->setDb($old = $this->sqlite('old'));
        $API = $this->loggedIn($settings);
        $this->save($API);

        $settings->setDb($new = $this->sqlite('new'));
        $API->initDb();

        // Not moved: until the next save, the session file points to the old row, which stays where it is.
        $this->assertSame(0, SessionDatabaseSwitchTestSession::$unserialized);
        $this->assertNull(self::row($new, '1_MTProto_session'));
        $this->load($API);
        SessionDatabaseSwitchTestSession::$unserialized = 0;

        $this->save($API);

        $this->assertSame(0, SessionDatabaseSwitchTestSession::$unserialized);
        $this->assertNull(self::row($old, '1_MTProto_session'));
        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($new, '1_MTProto_session'));
        $this->load($API);
    }

    public function testLogin(): void
    {
        $settings = new Settings;
        $settings->setDb($db = $this->sqlite('db'));
        $API = $this->client($settings);
        $API->initDb();
        $this->save($API);
        $tmpTable = $API->getDbPrefix().'_MTProto_session';
        $this->assertStringStartsWith('tmp_', $tmpTable);

        // Logging in changes the table prefix.
        $API->authorization = ['user' => ['_' => 'user', 'id' => 1, 'self' => true, 'bot' => false]];
        $API->initDb();
        $this->save($API);

        $this->assertSame(0, SessionDatabaseSwitchTestSession::$unserialized);
        $this->assertNull(self::row($db, $tmpTable));
        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($db, '1_MTProto_session'));
        $this->load($API);
    }

    /**
     * Older versions pointed to the session row with the database's settings as they are (cached): the row is the
     * same, and must not be deleted as if it was elsewhere.
     */
    public function testPointerOfAnOlderVersion(): void
    {
        $settings = new Settings;
        $settings->setDb($db = $this->sqlite('db'));
        $API = $this->loggedIn($settings);
        $location = new DbArrayBuilder('1_MTProto_session', $db->getOrmSettings(), KeyType::STRING, ValueType::SCALAR);
        $this->assertNotEquals($location, MTProto::sessionRow('1_MTProto_session', $db->getOrmSettings()));
        $API->setSessionLocation($location);

        $this->save($API);

        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($db, '1_MTProto_session'));
        $this->load($API);
    }

    /**
     * Settings naming the same database in another way (here, another path to the same file): the previous row is
     * the one just saved.
     */
    public function testSameDatabaseUnderAnotherName(): void
    {
        $settings = new Settings;
        $settings->setDb($this->sqlite('db'));
        $API = $this->loggedIn($settings);
        $this->save($API);

        $settings->setDb($db = (new Sqlite)->setPath("{$this->dir}/./db.sqlite"));
        $API->initDb();
        $this->save($API);

        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($db, '1_MTProto_session'));
        $this->load($API);
    }

    public function testSwitchToMemory(): void
    {
        $settings = new Settings;
        $settings->setDb($db = $this->sqlite('db'));
        $API = $this->loggedIn($settings);
        $this->save($API);

        $settings->setDb(new Settings\Database\Memory);
        $API->initDb();
        $this->save($API);

        // Saved to the session file only.
        $this->assertNull(self::row($db, '1_MTProto_session'));
        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, $API->wrapper->getSession()->unserialize());
    }

    /**
     * Changing the serializer on the same database must not misread a marker or delete the session row.
     */
    public function testSerializerChangeOnSameDatabase(): void
    {
        $settings = new Settings;
        $settings->setDb($db = $this->sqlite('db')->setSerializer(SerializerType::SERIALIZE));
        $API = $this->loggedIn($settings);
        $this->save($API);

        // Previous location had another serializer (always testable without ext-igbinary).
        $API->setSessionLocation(MTProto::sessionRow(
            '1_MTProto_session',
            new SqliteSettings("{$this->dir}/db.sqlite", new Json, 0, false),
        ));
        $this->save($API);
        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($db, '1_MTProto_session'));
        $this->load($API);

        // Same database under another path and another serializer at the same time.
        $API->setSessionLocation(MTProto::sessionRow(
            '1_MTProto_session',
            new SqliteSettings("{$this->dir}/./db.sqlite", new Json, 0, false),
        ));
        $this->save($API);
        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($db, '1_MTProto_session'));
        $this->load($API);

        if (\extension_loaded('igbinary')) {
            $settings->setDb($db = $this->sqlite('db')->setSerializer(SerializerType::IGBINARY));
            $API->initDb();
            $this->save($API);

            $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($db, '1_MTProto_session'));
            $this->load($API);
        }
    }

    /**
     * If login changes the table prefix while safe.php is being written, sessionSaved() must track the location that
     * was actually written rather than deleting it.
     */
    public function testPrefixChangeDuringSerialize(): void
    {
        $settings = new Settings;
        $settings->setDb($db = $this->sqlite('db'));
        $API = $this->client($settings);
        $API->initDb();
        $this->save($API);
        $tmpTable = $API->getDbPrefix().'_MTProto_session';

        $session = $API->wrapper->getSession();
        $saved = $API->serializeSession(new SessionDatabaseSwitchTestSession);
        $session->serialize($saved, $session->getSessionPath());

        // Login completes before sessionSaved() runs.
        $API->authorization = ['user' => ['_' => 'user', 'id' => 1, 'self' => true, 'bot' => false]];
        $API->sessionSaved($saved instanceof DbArrayBuilder ? $saved : null);

        // safe.php still points to tmpTable, so tmpTable must still be intact.
        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($db, $tmpTable));
        $this->load($API);

        // The next save writes to the logged-in table and deletes tmpTable.
        $API->initDb();
        $this->save($API);
        $this->assertNull(self::row($db, $tmpTable));
        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($db, '1_MTProto_session'));
        $this->load($API);
    }

    /**
     * Logging out after switching to Memory before a save must still clear the previous database's session row.
     */
    public function testDeleteSessionAfterSwitchToMemory(): void
    {
        $settings = new Settings;
        $settings->setDb($db = $this->sqlite('db'));
        $API = $this->loggedIn($settings);
        $this->save($API);

        $settings->setDb(new Settings\Database\Memory);
        $API->initDb();
        $API->deleteSession();

        $this->assertNull(self::row($db, '1_MTProto_session'));
    }

    /**
     * Steady-state saves reuse the built DbArray rather than re-running table setup on every save.
     */
    public function testSessionRowReusedAcrossSaves(): void
    {
        $settings = new Settings;
        $settings->setDb($this->sqlite('db'));
        $API = $this->loggedIn($settings);
        $prop = new ReflectionProperty($API, 'sessionRow');

        $this->save($API);
        $first = $prop->getValue($API);
        $this->assertNotNull($first);

        $this->save($API);
        $this->assertSame($first, $prop->getValue($API));
    }

    /**
     * Cleaning up a removed SQLite database must not recreate an empty file at the old path.
     */
    public function testSwitchFromMissingSqliteFileDoesNotRecreateIt(): void
    {
        $settings = new Settings;
        $settings->setDb($old = $this->sqlite('old'));
        $API = $this->loggedIn($settings);
        $this->save($API);

        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($old->getPath().$suffix)) {
                unlink($old->getPath().$suffix);
            }
        }

        $settings->setDb($new = $this->sqlite('new'));
        $API->initDb();
        $this->save($API);

        $this->assertFileDoesNotExist($old->getPath());
        $this->assertInstanceOf(SessionDatabaseSwitchTestSession::class, self::row($new, '1_MTProto_session'));
    }
}
