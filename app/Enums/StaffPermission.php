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

    /**
     * Where it applies: in the shop app, or on the shop's public website.
     */
    public function area(): string
    {
        return $this === self::Website ? 'website' : 'shop';
    }

    public function isOnByDefault(): bool
    {
        return $this !== self::ManageDoctors && in_array($this, [self::Orders, self::Chats, self::Products, self::Customers, self::Posts], true);
    }

    /**
     * Whether a clinic has anything this switch is about: chats and deleting. The rest are a shop's sections.
     */
    public function appliesToClinic(): bool
    {
        return in_array($this, [self::Chats, self::Delete, self::ManageDoctors], true);
    }

    /**
     * Whether the switch exists for this business: Doctors and services is a clinic's alone.
     */
    public function existsFor(Shop $shop): bool
    {
        return $this !== self::ManageDoctors || $shop->isClinic();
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
        };
    }

    /**
     * What it lets them see and do, in one sentence (translation key). A clinic and an AI responder have no orders or
     * products, so their two switches are described in their own words.
     */
    public function description(BusinessType $businessType = BusinessType::Shop): string
    {
        $own = match ([$businessType, $this]) {
            [BusinessType::Responder, self::Chats] => 'Read and answer customers’ Instagram, Facebook and WhatsApp chats.',
            [BusinessType::Responder, self::Customers] => 'See the people who wrote to you: their contacts and who is a lead, and add and edit them.',
            [BusinessType::Responder, self::Delete] => 'Delete chats, posts and customers.',
            [BusinessType::Clinic, self::Chats] => 'Read and answer patients’ Instagram, Facebook and WhatsApp chats.',
            [BusinessType::Clinic, self::Delete] => 'Delete chats.',
            [BusinessType::Clinic, self::ManageDoctors] => 'Change doctors’ profiles, services, prices and working hours. Without it reception can look but not change.',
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
        };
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
     * @param  array<string, mixed>|null  $chosen
     * @return array<string, bool>
     */
    public static function resolve(?array $chosen): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $permission): array => [
            $permission->value => array_key_exists($permission->value, $chosen ?? []) ? (bool) $chosen[$permission->value] : $permission->isOnByDefault(),
        ])->all();
    }
}
