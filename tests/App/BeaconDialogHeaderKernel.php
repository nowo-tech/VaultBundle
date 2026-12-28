<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App;

/**
 * 2.12.0 test kernel: the item dialog kernel with Beacon's header names (`nowo_ui_kit.remote_dialog`:
 * `X-Beacon-Dialog`, `X-Beacon-Redirect`), which both item controllers must honour.
 */
final class BeaconDialogHeaderKernel extends ItemDialogKernel
{
    protected function dialogRequestHeader(): string
    {
        return 'X-Beacon-Dialog';
    }
}
