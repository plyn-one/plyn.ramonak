<?php
declare(strict_types=1);

namespace Ramonak\State;

/**
 * Experimental contract. A successful put durably installs exactly these bytes at
 * the immutable name; existing identical bytes are OK, different bytes are refused.
 * get returns the complete object or throws. No list, overwrite, or delete is needed.
 */
interface ObjectStore
{
    public function put(string $name, string $bytes): void;
    public function get(string $name): string;
}
