<?php

namespace App\Enums;

use App\Models\Shop;

/**
 * What the owner lets one staff member do, switch by switch (Team → a person). Owners can always do everything; shop
 * details, connected accounts, the team and the plan stay the owner's alone.
 *
 * A member without saved choices gets the defaults: what staff could always do (take orders, answer chats, keep
 * products, customers and posts up to date). Money, deleting, sales, ads and the website are off until switched on.
 */
enum StaffPermission: string
{
    case Orders = 'orders';
    case Chats = 'chats';
    case Products = 'products';
    case Customers = 'customers';
    case Posts = 'posts';
    case Sales = 'sales';
    case Ads = 'ads';
    case Money = 'money';
    case Delete = 'delete';
    case Website = 'website';
    case ManageDoctors = 'manage_doctors';
    case OwnVisits = 'own_visits';
    case Handover = 'hand_over';
    case OwnMoney = 'own_money';

    /**
     * Where it applies: in the shop app, or on the shop's public website.
     */
    public function area(): string
    {
        return $this === self::Website ? 'website' : 'shop';
    }

    public function isOnByDefault(): bool
    {
        return in_array($this, [self::Orders, self::Chats, self::Products, self::Customers, self::Posts, self::ManageDoctors], true);
    }

    /**
     * Whether the switch is one of a clinic doctor's: their own visits, handing visits over, their own
     * finances, and (as an extra) chats.
     */
    public function isDoctorSwitch(): bool
    {
        return in_array($this, [self::Chats, self::OwnVisits, self::Handover, self::OwnMoney], true);
    }

    /**
     * Whether a switch is only a doctor's, so reception's list does not show it.
     */
    public function isDoctorOnly(): bool
    {
        return in_array($this, [self::OwnVisits, self::Handover, self::OwnMoney], true);
    }

    /**
     * The default for this role: a doctor can work fully with their own visits from the start; chats are an extra.
     */
    public function isOnByDefaultFor(ShopRole $role): bool
    {
        return $role === ShopRole::Doctor ? in_array($this, [self::OwnVisits, self::Handover, self::OwnMoney], true) : $this->isOnByDefault();
    }

    /**
     * Whether a clinic has anything this switch is about: chats, deleting, money, doctors and their own switches. The rest
     * are a shop's sections.
     */
    public function appliesToClinic(): bool
    {
        return in_array($this, [self::Chats, self::Delete, self::Money, self::ManageDoctors, self::OwnVisits, self::Handover, self::OwnMoney], true);
    }

    /**
     * Whether the switch exists for this business: Doctors and services and the doctors' own switches are a clinic's
     * alone, and an AI responder has no money screens.
     */
    public function existsFor(Shop $shop): bool
    {
        if ($this === self::Money) {
            return ! $shop->isResponder();
        }

        return ! in_array($this, [self::ManageDoctors, self::OwnVisits, self::Handover, self::OwnMoney], true) || $shop->hasBookings();
    }

    /**
     * Short name (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Orders => 'Orders',
            self::Chats => 'Chats',
            self::Products => 'Products and stock',
            self::Customers => 'Customers',
            self::Posts => 'Posts',
            self::Sales => 'Sales and discounts',
            self::Ads => 'Ads',
            self::Money => 'Money and profit',
            self::Delete => 'Deleting',
            self::Website => 'Website',
            self::ManageDoctors => 'Doctors and services',
            self::OwnVisits => 'Own visits',
            self::Handover => 'Hand visits to colleagues',
            self::OwnMoney => 'Own finances',
        };
    }

    /**
     * What it lets them see and do, in one sentence (translation key). A clinic and an AI responder have no orders or
     * products, so their two switches are described in their own words.
     */
    public function description(BusinessType $businessType = BusinessType::Shop): string
    {
        $businessType = $businessType->hasBookings() ? BusinessType::Clinic : $businessType;

        $own = match ([$businessType, $this]) {
            [BusinessType::Responder, self::Chats] => 'Read and answer customers’ Instagram, Facebook and WhatsApp chats.',
            [BusinessType::Responder, self::Customers] => 'See the people who wrote to you: their contacts and who is a lead, and add and edit them.',
            [BusinessType::Responder, self::Delete] => 'Delete chats, posts and customers.',
            [BusinessType::Clinic, self::Chats] => 'Read and answer patients’ Instagram, Facebook and WhatsApp chats.',
            [BusinessType::Clinic, self::Delete] => 'Delete chats.',
            [BusinessType::Clinic, self::Money] => 'See the income, expenses and profit of the clinic and of each doctor.',
            [BusinessType::Clinic, self::ManageDoctors] => 'Change doctors’ profiles, services, prices and working hours. Without it an operator can look but not change.',
            default => null,
        };

        return $own ?? match ($this) {
            self::Orders => 'See, take and update orders: statuses, couriers and delivery details.',
            self::Chats => 'Read and answer buyers’ Instagram and Facebook chats, use saved replies and import chats.',
            self::Products => 'Add and edit products, prices, stock, photos and categories, and import products from a file.',
            self::Customers => 'See buyers’ contacts and order history, add and edit customers.',
            self::Posts => 'Create, schedule and publish Instagram and Facebook posts.',
            self::Sales => 'Create, change and end sales and discounts.',
            self::Ads => 'Connect ad accounts and see ad results and spend. The AI ads advice also needs Money and profit, as it talks about margins.',
            self::Money => 'See and change cost prices, and see margins, profit, expenses and money reports, and download them.',
            self::Delete => 'Delete orders, products, customers, chats and posts they can work with.',
            self::Website => 'Change the website’s design, texts, photos and address, and publish it.',
            self::ManageDoctors => 'Change doctors’ profiles, services and working hours.',
            self::OwnVisits => 'Book, move and cancel visits in their own calendar, and see their own patients.',
            self::Handover => 'Give a visit to another doctor, and see when colleagues are free (never their patients).',
            self::OwnMoney => 'See the income from their own visits, never colleagues’ numbers or the business’s costs.',
        };
    }

    /**
     * The switches the owner can flip for staff, or for a clinic's doctors, in order, with what each allows.
     *
     * @return list<array{key: string, label: string, description: string, area: string, default: bool}>
     */
    public static function listFor(Shop $shop, bool $doctors): array
    {
        return collect(self::cases())
            // Ads is switched off for now, so its switch is not offered.
            ->reject(fn (self $permission): bool => $permission === self::Ads)
            ->filter(fn (self $permission): bool => $permission->existsFor($shop))
            ->filter(fn (self $permission): bool => $doctors
                ? $permission->isDoctorSwitch()
                : ! $permission->isDoctorOnly() && ($shop->isShop() || $permission->appliesToClinic() || ($shop->isResponder() && $permission === self::Customers)))
            ->map(fn (self $permission): array => [
                'key' => $permission->value,
                'label' => __($permission->label()),
                'description' => __($permission->description($shop->business_type)),
                'area' => $permission->area(),
                'default' => $permission->isOnByDefaultFor($doctors ? ShopRole::Doctor : ShopRole::Staff),
            ])->values()->all();
    }

    /**
     * The defaults, for a member without saved choices.
     *
     * @return array<string, bool>
     */
    public static function defaults(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $permission): array => [$permission->value => $permission->isOnByDefault()])->all();
    }

    /**
     * Saved choices made whole: every permission, unknown ones dropped, missing ones at their default.
     *
     * A doctor's map holds only their own switches; everything else stays off.
     *
     * @param  array<string, mixed>|null  $chosen
     * @return array<string, bool>
     */
    public static function resolve(?array $chosen, ShopRole $role = ShopRole::Staff): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $permission): array => [
            $permission->value => ($role !== ShopRole::Doctor || $permission->isDoctorSwitch())
                && (array_key_exists($permission->value, $chosen ?? []) ? (bool) $chosen[$permission->value] : $permission->isOnByDefaultFor($role)),
        ])->all();
    }
}
