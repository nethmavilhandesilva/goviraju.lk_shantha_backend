<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * php artisan device:lock pos12345            lock the account (registers on its next login)
 * php artisan device:lock pos12345 --reset    forget the registered device (to move to a new PC)
 * php artisan device:lock pos12345 --off      remove the lock
 */
class DeviceLock extends Command
{
    protected $signature = 'device:lock {user_id} {--reset : forget the registered device} {--off : remove the device lock}';
    protected $description = 'Lock a login to one device, reset its registered device, or remove the lock';

    public function handle(): int
    {
        $user = User::where('user_id', $this->argument('user_id'))->first();
        if (!$user) {
            $this->error('No such user.');
            return self::FAILURE;
        }

        if ($this->option('off')) {
            $user->forceFill(['device_locked' => false, 'device_public_key' => null, 'device_registered_at' => null])->save();
            $this->info("Device lock removed for {$user->user_id}.");
        } elseif ($this->option('reset')) {
            $user->forceFill(['device_public_key' => null, 'device_registered_at' => null])->save();
            $user->tokens()->delete();
            $this->info("{$user->user_id}: registered device cleared. The next login registers the new device.");
        } else {
            $user->forceFill(['device_locked' => true])->save();
            $this->info("{$user->user_id} is device-locked" . ($user->device_public_key ? ' (device already registered).' : '. The next login registers the device.'));
        }

        return self::SUCCESS;
    }
}
