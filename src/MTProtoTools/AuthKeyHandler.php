<?php declare(strict_types=1);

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

namespace danog\MadelineProto\MTProtoTools;

use Amp\Cancellation;
use AssertionError;
use danog\MadelineProto\DataCenter;
use danog\MadelineProto\Logger;
use phpseclib4\Math\BigInteger;

/**
 * @property DataCenter $datacenter
 *
 * @internal
 */
trait AuthKeyHandler
{
    /**
     * Get diffie-hellman configuration.
     *
     * @return array{p: BigInteger, g: BigInteger, version: int, ...}
     */
    public function getDhConfig(?Cancellation $cancellation = null): array
    {
        $dh_config = $this->methodCallAsyncRead('messages.getDhConfig', ['version' => $this->dh_config['version'], 'random_length' => 0, 'cancellation' => $cancellation]);
        if ($dh_config['_'] === 'messages.dhConfigNotModified') {
            $this->logger->logger('DH configuration not modified', Logger::VERBOSE);
            if (!isset($this->dh_config['p'], $this->dh_config['g'])) {
                throw new AssertionError('The DH configuration is not modified, but we never got it!');
            }
            return $this->dh_config;
        }
        $p = new BigInteger((string) $dh_config['p'], 256);
        $g = new BigInteger($dh_config['g']);
        Crypt::checkPG($p, $g);
        return $this->dh_config = ['p' => $p, 'g' => $g, 'version' => $dh_config['version']] + $dh_config;
    }
}
