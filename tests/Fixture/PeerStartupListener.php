<?php

declare(strict_types=1);

namespace SuperKernel\Aop\Tests\Fixture;

use SuperKernel;
use SuperKernel\Attribute\Listener;
use SuperKernel\Contract\ListenerInterface;

use const PHP_INT_MAX;

#[Listener(PHP_INT_MAX)]
final class PeerStartupListener implements ListenerInterface
{
    public function listen(): array
    {
        return [
            SuperKernel\Event\BeforeApplicationStart::class,
        ];
    }

    public function process(object $event): void
    {
    }
}
