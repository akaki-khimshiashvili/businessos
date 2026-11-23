<?php

namespace Database\Seeders;

use App\Enums\ShopRole;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Demo shop with an owner and a staff member.
     * Then its catalog, customers and ~6 months of orders and expenses.
     */
    public function run(): void
    {
        $shop = Shop::query()->firstOrCreate(
            ['name' => 'ნინოს ბუტიკი'],
            ['phone' => '+995555000111', 'city' => 'თბილისი', 'address' => 'ვაჟა-ფშაველას გამზ. 12', 'settings' => ['type' => 'clothing']],
        );

        $owner = User::query()->firstOrCreate(
            ['email' => 'owner@demo.ge'],
            [
                'name' => 'ნინო ბერიძე',
                'phone' => '+995555000111',
                'password' => 'Demo-Shop-2026',
                'locale' => 'ka',
                'email_verified_at' => now(),
            ],
        );

        $staff = User::query()->firstOrCreate(
            ['email' => 'staff@demo.ge'],
            [
                'name' => 'ლუკა კაპანაძე',
                'phone' => '+995577000222',
                'password' => 'Demo-Staff-2026',
                'locale' => 'ka',
                'email_verified_at' => now(),
            ],
        );

        $shop->addMember($owner, ShopRole::Owner);
        $shop->addMember($staff, ShopRole::Staff);

        $this->callWith(CatalogSeeder::class, ['shop' => $shop]);
        $this->callWith(DemoActivitySeeder::class, ['shop' => $shop, 'owner' => $owner, 'staff' => $staff]);
        $this->callWith(ChatInboxSeeder::class, ['shop' => $shop, 'owner' => $owner]);
    }
}
