<?php

namespace Tests\Support;

use Illuminate\Foundation\Console\Kernel;
use Symfony\Component\Console\Command\Command;

final class A1PreparedConsoleKernel extends Kernel
{
    public function call($command, array $parameters = [], $outputBuffer = null)
    {
        if ($command instanceof Command || is_string($command)) {
            A1PreparedSchemaGuard::assertArtisanCommandAllowed($command, A1PreparedSchemaGuard::enabled());
        }

        return parent::call($command, $parameters, $outputBuffer);
    }
}
