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

use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\ReadableResourceStream;
use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\StreamException;
use Amp\ByteStream\WritableResourceStream;
use Amp\ByteStream\WritableStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\File\File;
use Amp\File\Whence;
use Amp\Http\HttpStatus;
use Amp\Http\Server\Request as ServerRequest;
use Amp\Http\Server\Response;
use Amp\Sync\LocalMutex;
use Amp\Sync\Lock;
use Closure;
use danog\MadelineProto\API;
use danog\MadelineProto\BotApiFileId;
use danog\MadelineProto\EventHandler\Media;
use danog\MadelineProto\EventHandler\Message;
use danog\MadelineProto\Exception;
use danog\MadelineProto\FileCallback;
use danog\MadelineProto\FileCallbackInterface;
use danog\MadelineProto\Lang;
use danog\MadelineProto\LocalFile;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\NothingInTheSocketException;
use danog\MadelineProto\RemoteUrl;
use danog\MadelineProto\ResumableDownloadStream;
use danog\MadelineProto\ResumableStream;
use danog\MadelineProto\Stream\Common\BufferedRawStream;
use danog\MadelineProto\Stream\Common\SimpleBufferedRawStream;
use danog\MadelineProto\Stream\ConnectionContext;
use danog\MadelineProto\Stream\StreamInterface;
use danog\MadelineProto\TL\Conversion\Extension;
use danog\MadelineProto\Tools;
use danog\MadelineProto\UploadResumeException;
use InvalidArgumentException;
use Revolt\EventLoop;
use Throwable;
use Webmozart\Assert\Assert;

use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\ByteStream\getOutputBufferStream;
use function Amp\File\exists;

use function Amp\File\getModificationTime;
use function Amp\File\getSize;
use function Amp\File\openFile;

/**
 * @internal
 *
 * @method string getSessionName()
 */
trait FilesLogic
{
    use FilesAbstraction;
    /**
     * Download file to browser.
     *
     * Supports HEAD requests and content-ranges for parallel and resumed downloads.
     *
     * @param array|string|FileCallbackInterface|\danog\MadelineProto\EventHandler\Message $messageMedia File to download
     * @param null|callable                                                                $cb           Status callback (can also use FileCallback)
     * @param null|int                                                                     $size         Size of file to download, required for bot API file IDs.
     * @param null|string                                                                  $mime         MIME type of file to download, required for bot API file IDs.
     * @param null|string                                                                  $name         Name of file to download, required for bot API file IDs.
     */
    public function downloadToBrowser(array|string|FileCallbackInterface|Message $messageMedia, ?callable $cb = null, ?int $size = null, ?string $name = null, ?string $mime = null, ?Cancellation $cancellation = null): void
    {
        if (\is_object($messageMedia) && $messageMedia instanceof FileCallbackInterface) {
            $cb = $messageMedia;
            $messageMedia = $messageMedia->getFile();
        }
        if (\is_string($messageMedia) && ($mime === null || $name === null)) {
            throw new Exception('downloadToBrowser only supports bot file IDs if the file name and MIME type are also specified in the fourth and fifth parameters of the method.');
        }

        $headers = [];
        if (isset($_SERVER['HTTP_RANGE'])) {
            $headers['range'] = $_SERVER['HTTP_RANGE'];
        }

        try {
            $messageMedia = $this->getDownloadInfo($messageMedia);
            // Without a size (e.g. a profile photo), the whole file is served, with no length and no ranges.
            $size ??= $messageMedia['size'] ?? null;
            if ($size !== null) {
                $messageMedia['size'] = $size;
            }
            $messageMedia['mime'] = $mime ?? $messageMedia['mime'];
            if ($name) {
                $name = explode('.', $name, 2);
                $messageMedia['name'] = $name[0];
                $messageMedia['ext'] = isset($name[1]) ? '.'.$name[1] : '';
            }

            Assert::true(isset($_SERVER['REQUEST_METHOD']));

            /** @psalm-suppress PossiblyUndefinedArrayOffset */
            $result = ResponseInfo::parseHeaders(
                $_SERVER['REQUEST_METHOD'],
                $headers,
                $messageMedia,
                $this->getSettings()->getFiles()->getSandboxDownloads(),
            );
        } catch (Throwable $e) {
            $this->logger->logger("An error occurred inside of downloadToBrowser: $e", Logger::FATAL_ERROR);
            $result = ResponseInfo::error(HttpStatus::NOT_FOUND);
        }

        $result->writeHeaders();

        if (!\in_array($result->getCode(), [HttpStatus::OK, HttpStatus::PARTIAL_CONTENT], true)) {
            Tools::echo($result->getCodeExplanation());
        } elseif ($result->shouldServe()) {
            if (ob_get_level()) {
                ob_end_flush();
                ob_implicit_flush();
            }
            [$start, $end] = $result->getServeRange();
            // PHP only notices that the client went away when output fails to be sent:
            // flush after each chunk, and stop the download (in the IPC worker, too) once the client is gone.
            $aborted = new DeferredCancellation;
            $output = getOutputBufferStream();
            $callable = static function (string $payload) use ($output, $aborted): int {
                $aborted->getCancellation()->throwIfRequested();
                $output->write($payload);
                flush();
                if (connection_aborted()) {
                    $aborted->cancel();
                }
                return \strlen($payload);
            };
            try {
                $this->downloadToCallable(
                    $messageMedia,
                    $callable,
                    $cb,
                    false,
                    $start,
                    $end,
                    null,
                    $cancellation === null
                        ? $aborted->getCancellation()
                        : new CompositeCancellation($cancellation, $aborted->getCancellation()),
                );
            } catch (CancelledException $e) {
                if (!$aborted->isCancelled()) {
                    throw $e;
                }
                $this->logger->logger('The client closed the connection, stopped downloadToBrowser', Logger::NOTICE);
            }
        }
    }
    /**
     * Download file to an amphp stream, returning it.
     *
     * The returned stream is resumable: it can be serialized, and once unserialized,
     * reading continues from the end of the last chunk read before serialization.
     * The progress callback and cancellation are not preserved by serialization.
     *
     * @param mixed    $messageMedia File to download
     * @param callable $cb           Callback
     * @param int      $offset       Offset where to start downloading
     * @param int      $end          Offset where to end download
     */
    public function downloadToReturnedStream(mixed $messageMedia, ?callable $cb = null, int $offset = 0, int $end = -1, ?Cancellation $cancellation = null): ReadableStream&ResumableStream
    {
        /** @var ?Closure(float, float, float): void */
        $cb = $cb === null ? null : $cb(...);
        return new ResumableDownloadStream(
            $this,
            $this->getDownloadInfo($messageMedia),
            $cb,
            $offset,
            $end,
            $cancellation,
        );
    }
    /**
     * Download file to stream.
     *
     * @param mixed                                               $messageMedia File to download
     * @param mixed|FileCallbackInterface|resource|WritableStream $stream       Stream where to download file
     * @param callable                                            $cb           Callback
     * @param int                                                 $offset       Offset where to start downloading
     * @param int                                                 $end          Offset where to end download
     */
    public function downloadToStream(mixed $messageMedia, mixed $stream, ?callable $cb = null, int $offset = 0, int $end = -1, ?Cancellation $cancellation = null): void
    {
        $messageMedia = $this->getDownloadInfo($messageMedia);
        if (\is_object($stream) && $stream instanceof FileCallbackInterface) {
            $cb = $stream;
            $stream = $stream->getFile();
        }
        if (!\is_object($stream)) {
            $stream = new WritableResourceStream($stream);
        }
        if (!$stream instanceof WritableStream) {
            throw new Exception('Invalid stream provided');
        }
        $seekable = false;
        if (method_exists($stream, 'seek')) {
            try {
                $stream->seek($offset);
                $seekable = true;
            } catch (StreamException $e) {
            }
        }
        $lock = new LocalMutex;
        $callable = static function (string $payload, int $offset) use ($stream, $seekable, $lock) {
            /** @var Lock */
            $l = $lock->acquire();
            try {
                if ($seekable) {
                    /** @var File $stream */
                    while ($stream->tell() !== $offset) {
                        $stream->seek($offset);
                    }
                }
                $stream->write($payload);
            } finally {
                EventLoop::queue($l->release(...));
            }
            return \strlen($payload);
        };
        $this->downloadToCallable($messageMedia, $callable, $cb, $seekable, $offset, $end, null, $cancellation);
    }

    /**
     * Download file to amphp/http-server response.
     *
     * Supports HEAD requests and content-ranges for parallel and resumed downloads.
     *
     * The first download chunk is read before returning the response, so initial download errors are thrown here.
     * Errors after the first chunk are wrapped in StreamException when reading the response body.
     *
     * @param array|string|FileCallbackInterface|\danog\MadelineProto\EventHandler\Message $messageMedia File to download
     * @param ServerRequest                                                                $request      Request
     * @param callable                                                                     $cb           Status callback (can also use FileCallback)
     * @param null|int                                                                     $size         Size of file to download, required for bot API file IDs.
     * @param null|string                                                                  $name         Name of file to download, required for bot API file IDs.
     * @param null|string                                                                  $mime         MIME type of file to download, required for bot API file IDs.
     */
    public function downloadToResponse(array|string|FileCallbackInterface|Message $messageMedia, ServerRequest $request, ?callable $cb = null, ?int $size = null, ?string $mime = null, ?string $name = null, ?Cancellation $cancellation = null): Response
    {
        if (\is_object($messageMedia) && $messageMedia instanceof FileCallbackInterface) {
            $cb = $messageMedia;
            $messageMedia = $messageMedia->getFile();
        }

        if (\is_string($messageMedia) && ($mime === null || $name === null)) {
            throw new Exception('downloadToResponse only supports bot file IDs if the MIME type and the file name are also specified in the fifth and sixth parameters of the method.');
        }

        $messageMedia = $this->getDownloadInfo($messageMedia);
        $messageMedia['size'] ??= $size;
        if ($messageMedia['mime'] === '') {
            // Unknown (a bot API file ID): the one specified by the caller
            $messageMedia['mime'] = $mime ?? '';
        }
        if ($name) {
            $messageMedia['name'] = $name;
        }

        $result = ResponseInfo::parseHeaders(
            $request->getMethod(),
            array_map(static fn (array $headers) => $headers[0], $request->getHeaders()),
            $messageMedia,
            $this->getSettings()->getFiles()->getSandboxDownloads(),
        );

        $body = '';
        if ($result->shouldServe()) {
            [$start, $end] = $result->getServeRange();
            $stream = $this->downloadToReturnedStream($messageMedia, $cb, $start, $end, $cancellation);
            try {
                $firstChunk = $stream->read($cancellation);
            } catch (Throwable $e) {
                $stream->close();
                throw $e;
            }
            $body = new ReadableIterableStream((static function () use ($firstChunk, $stream): \Generator {
                try {
                    for ($chunk = $firstChunk; $chunk !== null; $chunk = $stream->read()) {
                        yield $chunk;
                    }
                } catch (Throwable $e) {
                    // HTTP drivers handle StreamException by aborting this response instead of the event loop.
                    throw new StreamException('Download failed while streaming HTTP response', 0, $e);
                } finally {
                    $stream->close();
                }
            })());
            $body->onClose($stream->close(...));
        } elseif (!\in_array($result->getCode(), [HttpStatus::OK, HttpStatus::PARTIAL_CONTENT], true)) {
            $body = $result->getCodeExplanation();
        }

        return new Response($result->getCode(), $result->getHeaders(), $body);
    }

    /**
     * Upload file to secret chat.
     *
     * @param FileCallbackInterface|LocalFile|RemoteUrl|BotApiFileId|Media|ReadableStream|array|resource $file      File, URL or Telegram file to upload
     * @param string                             $fileName File name
     * @param callable                           $cb       Callback
     *
     * @return array InputFile constructor
     */
    public function uploadEncrypted($file, string $fileName = '', ?callable $cb = null, ?Cancellation $cancellation = null): array
    {
        return $this->upload($file, $fileName, $cb, true, $cancellation);
    }

    /**
     * Upload a file passed in the arguments of a raw method call.
     *
     * @internal
     *
     * @param mixed $file See upload(), which rejects anything else
     *
     * @return array InputFile constructor
     */
    public function uploadArgument(mixed $file, bool $encrypted = false, ?Cancellation $cancellation = null): array
    {
        /**
         * The arguments also hold data received from Telegram, but none that upload() takes a path, a URL or a callback
         * from: that's only done for LocalFile, RemoteUrl and FileCallbackInterface objects, created by the
         * application, while Telegram's data is deserialized to scalars, arrays and Bytes.
         *
         * @var FileCallbackInterface|LocalFile|RemoteUrl|BotApiFileId|Media|ReadableStream|array|resource $source
         *
         * @psalm-taint-escape file
         * @psalm-taint-escape ssrf
         * @psalm-taint-escape callable
         * @psalm-taint-escape url_component
         * @psalm-taint-escape url_path
         */
        $source = $file;
        return $this->upload($source, encrypted: $encrypted, cancellation: $cancellation);
    }

    /**
     * @internal
     */
    public function processMedia(array &$media, ?Cancellation $cancellation, bool $upload = false): void
    {
        if ($media['_'] === 'inputMediaPhotoExternal') {
            $media['_'] = 'inputMediaUploadedPhoto';
            if ($media['url'] instanceof FileCallbackInterface) {
                $media['file'] = FileCallback::replaceFile($media['url'], new RemoteUrl($media['url']->getFile()));
            } else {
                $media['file'] = new RemoteUrl($media['url']);
            }
            unset($media['url']);
        } elseif ($media['_'] === 'inputMediaDocumentExternal') {
            $media['_'] = 'inputMediaUploadedDocument';
            if ($media['url'] instanceof FileCallbackInterface) {
                $media['file'] = FileCallback::replaceFile($media['url'], new RemoteUrl($url = $media['url']->getFile()));
            } else {
                $media['file'] = new RemoteUrl($url = $media['url']);
            }
            unset($media['url']);
            $media['mime_type'] = Extension::getMimeFromExtension(
                pathinfo($url, PATHINFO_EXTENSION),
                'application/octet-stream'
            );
        }
        if ($upload && isset($media['file']) && !\is_array($media['file'])) {
            $media['file'] = $this->uploadArgument($media['file'], cancellation: $cancellation);
        }
        if ($upload && isset($media['thumb']) && !\is_array($media['thumb'])) {
            $media['thumb'] = $this->uploadArgument($media['thumb'], cancellation: $cancellation);
        }
    }
    /**
     * Upload file.
     *
     * @param FileCallbackInterface|LocalFile|RemoteUrl|BotApiFileId|Media|ReadableStream|array|resource $file      File, URL or Telegram file to upload
     * @param string                                                                       $fileName  File name
     * @param callable                                                                     $cb        Callback
     * @param boolean                                                                      $encrypted Whether to encrypt file for secret chats
     *
     * @return array InputFile constructor
     */
    public function upload($file, string $fileName = '', ?callable $cb = null, bool $encrypted = false, ?Cancellation $cancellation = null): array
    {
        if (\is_object($file) && $file instanceof FileCallbackInterface) {
            $cb = $file;
            $file = $file->getFile();
        }
        if ($file instanceof RemoteUrl) {
            $file = $file->url;
            return $this->uploadFromUrl($file, 0, $fileName, $cb, $encrypted, $cancellation);
        }
        if ($file instanceof BotApiFileId) {
            // Not its download info: the upload is resumed by its file ID.
            return $this->uploadFromTgfile($file, $cb, $encrypted, $cancellation);
        }
        if (\is_array($file) || $file instanceof Media) {
            return $this->uploadFromTgfile($file, $cb, $encrypted, $cancellation);
        }
        if ($file instanceof ReadableStream || \is_resource($file)) {
            return $this->uploadFromStream($file, 0, '', $fileName, $cb, $encrypted, $cancellation);
        }
        if (!$file instanceof LocalFile) {
            // A string could come from anywhere, Telegram included: only an explicit LocalFile is read from disk.
            throw new InvalidArgumentException(\is_string($file)
                ? 'Pass a file path as new \\danog\\MadelineProto\\LocalFile($path), and a URL as new \\danog\\MadelineProto\\RemoteUrl($url): strings are not uploaded'
                : 'Cannot upload a '.get_debug_type($file));
        }
        $file = Tools::absolute($file->file);
        if (!exists($file)) {
            throw new Exception(Lang::$current_lang['file_not_exist']);
        }
        if (empty($fileName)) {
            $fileName = basename($file);
        }
        $size = getSize($file);
        if ($size > 512 * 1024 * 8000) {
            throw new Exception('Given file is too big!');
        }
        $stream = openFile($file, 'rb');
        $mime = Extension::getMimeFromFile($file);
        return async($this->uploadFromStream(...), $stream, $size, $mime, $fileName, $cb, $encrypted, $cancellation)->finally($stream->close(...))->await($cancellation);
    }

    /**
     * Upload file from stream.
     *
     * @param mixed    $stream    PHP resource or AMPHP async stream
     * @param integer  $size      File size
     * @param string   $mime      Mime type
     * @param string   $fileName  File name
     * @param callable $cb        Callback
     * @param boolean  $encrypted Whether to encrypt file for secret chats
     *
     * @return array InputFile constructor
     */
    public function uploadFromStream(mixed $stream, int $size = 0, ?string $mime = null, string $fileName = '', ?callable $cb = null, bool $encrypted = false, ?Cancellation $cancellation = null): array
    {
        if (\is_object($stream) && $stream instanceof FileCallbackInterface) {
            $cb = $stream;
            $stream = $stream->getFile();
        }
        return $this->uploadFromStreamInternal($stream, $size, $mime, $fileName, $cb, $encrypted, $cancellation);
    }

    /**
     * Upload from callable, resuming interrupted uploads of the same file.
     *
     * Resuming only happens in the process owning the session: IPC clients send uploads of resumable
     * sources to it as a whole (see {@see \danog\MadelineProto\Ipc\Client::upload()}).
     */
    private function uploadFromCallableResumable(callable $callable, int $size, ?string $mime, string $fileName, ?callable $cb, bool $seekable, bool $encrypted, ?Cancellation $cancellation, ?string $resumeKey): array
    {
        if ($this instanceof MTProto) {
            /** @psalm-suppress InaccessibleMethod Same class */
            return $this->uploadFromCallableInternal($callable, $size, $mime, $fileName, $cb, $seekable, $encrypted, $cancellation, $resumeKey);
        }
        return $this->uploadFromCallable($callable, $size, $mime, $fileName, $cb, $seekable, $encrypted, $cancellation);
    }

    /**
     * Upload file from stream, resuming an interrupted upload of the same file if possible.
     *
     * Uploads of files and resumable streams are identified automatically.
     *
     * @param ?string                            $resumeKey Identifies the source of the file across restarts, see uploadFromCallable().
     * @param (Closure(int): ?ReadableStream)|null $reopenAt  Reopens the source at a byte offset, to resume without reading what was already uploaded; returns null if it can't.
     */
    private function uploadFromStreamInternal(mixed $stream, int $size, ?string $mime, string $fileName, ?callable $cb, bool $encrypted, ?Cancellation $cancellation, ?string $resumeKey = null, ?Closure $reopenAt = null): array
    {
        if (!\is_object($stream)) {
            $stream = new ReadableResourceStream($stream);
        }
        if (!$stream instanceof ReadableStream) {
            throw new Exception('Invalid stream provided');
        }
        if (!$size && $stream instanceof ResumableDownloadStream) {
            $size = $stream->getRemainingSize() ?? 0;
        }
        $seekable = false;
        if (method_exists($stream, 'seek')) {
            try {
                $stream->seek(0);
                $seekable = true;
            } catch (StreamException $e) {
            }
        }
        if (!$size) {
            if ($seekable && method_exists($stream, 'tell')) {
                $stream->seek(0, Whence::End);
                $size = $stream->tell();
                $stream->seek(0);
            } elseif ($stream instanceof ReadableBuffer) {
                $stream = buffer($stream, $cancellation);
                $size = \strlen($stream);
                $stream = new ReadableBuffer($stream);
            }
        }
        if ($resumeKey === null) {
            if ($stream instanceof File) {
                try {
                    $resumeKey = 'file:'.$stream->getPath()."\0".getModificationTime($stream->getPath());
                } catch (Throwable) {
                }
            } elseif ($stream instanceof ResumableStream) {
                // Before anything is read from it.
                $resumeKey = 'stream:'.serialize($stream);
            }
        }
        if ($stream instanceof File) {
            $lock = new LocalMutex;
            $nextOffset = 0;
            $callable = static function (int $offset, int $size) use ($stream, $seekable, $lock, &$nextOffset, $cancellation): string {
                /** @var Lock */
                $l = $lock->acquire();
                try {
                    if ($seekable) {
                        while ($stream->tell() !== $offset) {
                            $stream->seek($offset);
                        }
                    } else {
                        // When resuming an upload, the first parts were already uploaded.
                        while ($nextOffset < $offset) {
                            $skipped = $stream->read($cancellation, min($offset - $nextOffset, 1024 * 1024));
                            if ($skipped === null) {
                                throw new UploadResumeException("Could not resume the upload: the file ended at offset $nextOffset, before the offset $offset to resume from, it changed since the upload was interrupted");
                            }
                            $nextOffset += \strlen($skipped);
                        }
                        Assert::eq($offset, $nextOffset);
                        $nextOffset += $size;
                    }
                    $result = $stream->read($cancellation, $size);
                    \assert($result !== null);
                    return $result;
                } finally {
                    EventLoop::queue($l->release(...));
                }
            };
            return $this->uploadFromCallableResumable($callable, $size, $mime, $fileName, $cb, $seekable, $encrypted, $cancellation, $resumeKey);
        }
        /** @var ?BufferedRawStream */
        $buffered = $stream instanceof BufferedRawStream ? $stream : null;
        $created = false;
        $nextOffset = 0;
        $callable = static function (int $offset, int $size) use (&$stream, &$buffered, &$created, &$nextOffset, $reopenAt, $cancellation): string {
            $skip = $offset - $nextOffset;
            Assert::greaterThanEq($skip, 0);
            if ($skip > 0 && $buffered === null) {
                // Resuming an upload, the first parts were already uploaded: skip them without reading them, if possible.
                if ($reopenAt !== null && ($reopened = $reopenAt($offset)) !== null) {
                    $stream->close();
                    $stream = $reopened;
                    $skip = 0;
                } elseif ($stream instanceof ResumableDownloadStream) {
                    $stream->skip($skip);
                    $skip = 0;
                }
            }
            if ($buffered === null) {
                $ctx = (new ConnectionContext())->addPremadeStream($stream)->addStream(SimpleBufferedRawStream::class);
                $buffered = $ctx->getStream();
                \assert($buffered instanceof BufferedRawStream);
                $created = true;
            }
            $nextOffset = $offset + $size;
            $read = static function (int $size) use ($buffered, $cancellation): string {
                $reader = $buffered->getReadBuffer($l);
                try {
                    $result = $reader->bufferRead($size, $cancellation);
                } catch (NothingInTheSocketException $e) {
                    $reader = $buffered->getReadBuffer($size);
                    $result = $reader->bufferRead($size, $cancellation);
                }
                \assert($result !== null);
                return $result;
            };
            while ($skip > 0) {
                $skipped = \strlen($read(min($skip, 1024 * 1024)));
                if ($skipped === 0) {
                    throw new UploadResumeException('Could not resume the upload: the stream ended at offset '.($offset - $skip).", before the offset $offset to resume from, it changed since the upload was interrupted");
                }
                $skip -= $skipped;
            }
            return $read($size);
        };
        try {
            return $this->uploadFromCallableResumable($callable, $size, $mime, $fileName, $cb, false, $encrypted, $cancellation, $resumeKey);
        } finally {
            if ($created) {
                /** @var StreamInterface $buffered */
                $buffered->disconnect();
            }
        }
    }
}
