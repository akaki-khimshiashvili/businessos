<?php

/**
 * Patients and their visits for the browser tests: php patients.php <command> '<json>'. Prints JSON after "@@".
 */

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\ServiceRecord;
use App\Models\Shop;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

$app = require __DIR__.'/bootstrap.php';
[, $command, $json] = $argv;
$data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
$shop = Shop::query()->findOrFail($data['shopId']);

$result = $app->make(CurrentShop::class)->runAs($shop, function () use ($command, $data, $shop): array {
    switch ($command) {
        case 'create':
            $customer = Customer::factory()->create(['shop_id' => $shop->id, 'name' => $data['name'], 'phone' => $data['phone'], 'notes' => null]);
            $own = Doctor::query()->where('user_id', $data['doctorUserId'])->firstOrFail();
            $colleague = Doctor::query()->whereKeyNot($own->id)->firstOrFail();
            $visits = [];

            foreach ($data['visits'] as $visit) {
                $start = CarbonImmutable::now($shop->timezone())->addDays($visit['days'])->setTimeFromTimeString($visit['time'] ?? '11:00')->setTimezone(config('app.timezone'));
                $visits[] = Appointment::factory()->create([
                    'shop_id' => $shop->id,
                    'customer_id' => $customer->id,
                    'doctor_id' => ($visit['colleague'] ?? false) ? $colleague->id : $own->id,
                    'patient_name' => $visit['patient'] ?? $customer->name,
                    'patient_phone' => $customer->phone,
                    'service_name' => $visit['service'],
                    'note' => $visit['note'] ?? null,
                    'price' => $visit['price'] ?? null,
                    'status' => AppointmentStatus::from($visit['status'] ?? 'completed'),
                    'starts_at' => $start,
                    'ends_at' => $start->addMinutes(30),
                ])->id;
            }

            return ['id' => $customer->id, 'visits' => $visits, 'doctor' => $own->name, 'colleague' => $colleague->name];

        case 'left':
            return [
                'contact' => Customer::query()->whereKey($data['id'])->exists(),
                'visits' => Appointment::query()->where('customer_id', $data['id'])->count(),
                'records' => ServiceRecord::query()->where('customer_id', $data['id'])->orderBy('date')->get()->map(fn (ServiceRecord $record): array => $record->attributesToArray())->all(),
            ];

        default:
            throw new InvalidArgumentException("Unknown command {$command}.");
    }
});

// The real nightly clean-up, as the scheduler runs it.
if ($data['cleanUp'] ?? false) {
    Artisan::call('visits:delete-old');
}

echo '@@'.json_encode($result, JSON_UNESCAPED_UNICODE);
