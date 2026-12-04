<?php

declare(strict_types=1);

namespace App;

final class UpdateKernel extends Kernel
{
    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/updater/'.$this->getEnvironment();
    }
}
