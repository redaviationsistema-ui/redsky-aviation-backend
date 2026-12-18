<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

class CharterPrivateStorageConfigurationTest extends TestCase
{
    public function test_missing_production_s3_settings_do_not_block_config_loading_but_fail_on_disk_use(): void
    {
        $previousEnvironment = $this->app['env'];
        $previousDisk = config('filesystems.disks.charter_private');

        try {
            $this->app['env'] = 'production';
            config()->set('filesystems.disks.charter_private', [
                'driver' => 'charter_private',
                'storage_driver' => 's3',
                'bucket' => '',
                'key' => '',
                'secret' => '',
                'region' => 'us-east-1',
                'throw' => true,
            ]);
            Storage::purge('charter_private');

            self::assertSame('s3', config('filesystems.disks.charter_private.storage_driver'));
            try {
                Storage::disk('charter_private');
                self::fail('Production private document storage must fail closed when S3 is incomplete.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('CHARTER_PRIVATE_S3_BUCKET', $exception->getMessage());
            }
        } finally {
            Storage::purge('charter_private');
            $this->app['env'] = $previousEnvironment;
            config()->set('filesystems.disks.charter_private', $previousDisk);
        }
    }

    public function test_development_uses_only_the_isolated_local_charter_root(): void
    {
        $previousDisk = config('filesystems.disks.charter_private');
        $root = sys_get_temp_dir().'/charter-private-config-test-'.bin2hex(random_bytes(8));

        try {
            config()->set('filesystems.disks.charter_private', [
                'driver' => 'charter_private',
                'storage_driver' => 'local',
                'root' => $root,
                'throw' => true,
            ]);
            Storage::purge('charter_private');

            self::assertSame($root.DIRECTORY_SEPARATOR.'contract.pdf', Storage::disk('charter_private')->path('contract.pdf'));
        } finally {
            Storage::purge('charter_private');
            config()->set('filesystems.disks.charter_private', $previousDisk);
        }
    }
}
