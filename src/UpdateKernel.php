<?php

declare(strict_types=1);

namespace App;

final class UpdateKernel extends Kernel
{
    private readonly string $cacheId;

    public function __construct(string $environment, bool $debug)
    {
        parent::__construct($environment, $debug);
        $this->cacheId = bin2hex(random_bytes(16));
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/updater/'.$this->getEnvironment().'/'.$this->cacheId;
    }
}
