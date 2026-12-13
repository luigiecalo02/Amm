<?php

namespace App\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

final class EnsureApplicationSchema
{
    private const REQUIRED_TABLE = 'user_notification_preferences';

    public function applyPending(): void
    {
        if (app()->runningUnitTests() || $this->migrating()) {
            return;
        }

        if ($this->hasRequiredTable()) {
            return;
        }

        try {
            Artisan::call('migrate', [
                '--force' => true,
                '--no-interaction' => true,
            ]);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public function hasRequiredTable(): bool
    {
        try {
            return Schema::hasTable(self::REQUIRED_TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    private function migrating(): bool
    {
        if (! app()->runningInConsole()) {
            return false;
        }

        $command = $_SERVER['argv'][1] ?? '';

        return str_starts_with($command, 'migrate');
    }
}
