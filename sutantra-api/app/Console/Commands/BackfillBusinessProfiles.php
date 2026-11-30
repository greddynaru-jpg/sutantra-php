<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * One-time, idempotent backfill for existing data:
 *  - one customer profile for each existing USER account that lacks one;
 *  - orders.customer_id for orders whose user now has a customer profile.
 *
 * Nothing is deleted or rewritten. Run with --dry-run first to review counts.
 */
final class BackfillBusinessProfiles extends Command
{
    protected $signature = 'business-profiles:backfill {--dry-run : Report what would change without writing}';

    protected $description = 'Backfill customer profiles and order links for existing users';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $customers = 0;

        User::query()
            ->where('role', User::ROLE_USER)
            ->whereDoesntHave('customer')
            ->orderBy('id')
            ->chunkById(100, function ($users) use ($dryRun, &$customers): void {
                foreach ($users as $user) {
                    $displayName = $user->name ?: $user->email;

                    if (! $dryRun) {
                        Customer::create([
                            'user_id' => $user->id,
                            'name' => $displayName,
                            'phone' => $user->phone,
                            'email' => $user->email,
                            'status' => Customer::STATUS_ACTIVE,
                            'billing_name' => $displayName,
                            'billing_phone' => $user->phone,
                            'billing_email' => $user->email,
                            'delivery_same_as_billing' => true,
                            'delivery_name' => $displayName,
                            'delivery_phone' => $user->phone,
                        ]);
                    }

                    $customers++;
                }
            });

        $customerIds = Customer::query()
            ->whereNotNull('user_id')
            ->pluck('id', 'user_id');

        $orders = 0;

        Order::query()
            ->whereNull('customer_id')
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->chunkById(500, function ($records) use ($customerIds, $dryRun, &$orders): void {
                foreach ($records as $order) {
                    $customerId = $customerIds[$order->user_id] ?? null;

                    if ($customerId === null) {
                        continue;
                    }

                    if (! $dryRun) {
                        $order->forceFill(['customer_id' => $customerId])->saveQuietly();
                    }

                    $orders++;
                }
            });

        $this->info(sprintf(
            'Customer profiles %s: %d',
            $dryRun ? 'to create' : 'created',
            $customers
        ));
        $this->info(sprintf(
            'Orders %s: %d',
            $dryRun ? 'to link' : 'linked',
            $orders
        ));

        if ($dryRun) {
            $this->warn('Dry run only. No changes were written.');
        }

        return self::SUCCESS;
    }
}
