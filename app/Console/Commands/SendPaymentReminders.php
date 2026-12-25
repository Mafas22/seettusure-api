<?php

namespace App\Console\Commands;

use App\Models\Group;
use App\Services\NotificationDispatcher;
use App\Services\SeettuCalculator;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendPaymentReminders extends Command
{
    protected $signature = 'seettu:send-reminders {--retry-only : Only retry failed notification deliveries}';
    protected $description = 'Send automatic payment reminders (3 days before, 1 day before, due date, overdue) and retry failed deliveries.';

    public function handle(SeettuCalculator $calculator, NotificationDispatcher $dispatcher): int
    {
        $retryStats = $dispatcher->retryFailed();

        if ($this->option('retry-only')) {
            $this->info("Retried failed deliveries: {$retryStats['retried_ok']} succeeded, {$retryStats['retried_failed']} still failed.");
            return self::SUCCESS;
        }

        $now = now();
        $today = $now->copy()->startOfDay();
        $sentTotal = 0;
        $skippedTotal = 0;

        $groups = Group::where('status', 'active')
            ->with(['members', 'contributions', 'agreement'])
            ->get();

        foreach ($groups as $group) {
            $matrix = $calculator->contributionMatrix($group, $now);
            $periodLabel = $group->periodLabel();
            $membersById = $group->members->keyBy('id');

            foreach ($matrix['members'] as $m) {
                if (($m['participation_status'] ?? 'active') !== 'active') {
                    continue;
                }
                $user = $membersById->get((int) $m['user_id']);
                if (! $user) {
                    continue;
                }

                foreach ($m['periods'] as $p) {
                    $state = $p['state'];
                    if (in_array($state, ['paid_on_time', 'paid_late', 'inactive'], true)) {
                        continue;
                    }

                    $due = Carbon::parse($p['due_date'])->startOfDay();
                    $daysUntil = (int) $today->diffInDays($due, false);
                    $amountText = 'Rs. ' . number_format(((int) $p['amount_cents']) / 100, 2);
                    $pNum = (int) $p['period_number'];

                    $title = null;
                    $message = null;
                    $dedupeKey = null;

                    if ($daysUntil === 3) {
                        $title = 'Payment Due in 3 Days';
                        $message = "Friendly reminder: {$periodLabel} {$pNum} ({$amountText}) for '{$group->name}' is due on {$p['due_date']}.";
                        $dedupeKey = "rem:g{$group->id}:u{$user->id}:p{$pNum}:3d";
                    } elseif ($daysUntil === 1) {
                        $title = 'Payment Due Tomorrow';
                        $message = "Reminder: {$periodLabel} {$pNum} ({$amountText}) for '{$group->name}' is due tomorrow ({$p['due_date']}).";
                        $dedupeKey = "rem:g{$group->id}:u{$user->id}:p{$pNum}:1d";
                    } elseif ($daysUntil === 0) {
                        $title = 'Payment Due Today';
                        $message = "Your {$periodLabel} {$pNum} payment of {$amountText} for '{$group->name}' is due today ({$p['due_date']}).";
                        $dedupeKey = "rem:g{$group->id}:u{$user->id}:p{$pNum}:due";
                    } elseif ($state === 'overdue') {
                        $lateFeeText = 'Rs. ' . number_format(((int) $p['late_fee_cents']) / 100, 2);
                        $title = 'Overdue Payment Alert';
                        $message = "Your {$periodLabel} {$pNum} payment ({$amountText}) for '{$group->name}' is overdue (due {$p['due_date']}). Estimated late fee: {$lateFeeText}.";
                        $dedupeKey = "rem:g{$group->id}:u{$user->id}:p{$pNum}:overdue:" . $today->toDateString();
                    }

                    if ($title && $dedupeKey) {
                        $res = $dispatcher->send($user, 'payment_reminders', $title, $message, (int) $group->id, $dedupeKey, true);
                        $sentTotal += $res['sent'];
                        $skippedTotal += $res['skipped'];
                    }
                }
            }
        }

        $this->info("Reminders sent: {$sentTotal}, duplicates skipped: {$skippedTotal}, retries ok: {$retryStats['retried_ok']}.");
        return self::SUCCESS;
    }
}
