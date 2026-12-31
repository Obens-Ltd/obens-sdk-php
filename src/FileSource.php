<?php

declare(strict_types=1);

namespace Obens\Sdk;

/**
 * A file to put in a farmer's file field. Use it as the field's value (or inside a list of them for a multi-file field)
 * and the SDK uploads the bytes and writes the link. A link needs no wrapper: put the address (a string) as the value.
 *
 *   FileSource::fromPath('/data/cert.pdf')        a file on disk, read when it is uploaded
 *   FileSource::fromBytes('cert.pdf', $bytes)     bytes you already have, with the name they are stored under
 */
final class FileSource
{
    private function __construct(public readonly string $name, private ?string $path, private ?string $bytes)
    {
    }

    public static function fromPath(string $path, ?string $name = null): self
    {
        return new self($name ?? basename($path), $path, null);
    }

    public static function fromBytes(string $name, string $bytes): self
    {
        if ($name === '') {
            throw new \InvalidArgumentException('a file made of bytes needs a name');
        }
        return new self($name, null, $bytes);
    }

    public function read(): string
    {
        if ($this->bytes !== null) {
            return $this->bytes;
        }
        $bytes = @file_get_contents((string) $this->path);
        if ($bytes === false) {
            throw new \RuntimeException('cannot read ' . $this->path);
        }
        return $bytes;
    }
}
