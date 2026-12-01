<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Models\SalesRep;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tracking:register-device {employee_code : Employee code of the rep the phone is assigned to} {identifier : Unique device identifier (e.g. asset tag)} {--name= : Optional device label}')]
#[Description('Assign a device to a rep and issue a new upload token (previous tokens for the device are revoked)')]
class RegisterDevice extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $salesRep = SalesRep::query()->where('employee_code', $this->argument('employee_code'))->first();

        if ($salesRep === null) {
            $this->components->error('No sales rep has that employee code.');

            return self::FAILURE;
        }

        $device = Device::query()->updateOrCreate(
            ['identifier' => $this->argument('identifier')],
            ['sales_rep_id' => $salesRep->id, 'name' => $this->option('name')],
        );

        $device->tokens()->delete();
        $token = $device->createToken('device-upload', [Device::ABILITY_UPLOAD_LOCATIONS]);

        $this->components->info("Device {$device->identifier} is assigned to {$salesRep->name} ({$salesRep->employee_code}).");
        $this->line('Upload token (shown once, store it on the device only):');
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
