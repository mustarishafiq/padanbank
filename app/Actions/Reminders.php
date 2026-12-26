<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CustomerContact;
use App\Models\Reminder;
use App\Models\User;
use App\Support\Money;
use App\Support\Overdue;
use App\Support\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** The app never sends anything by itself. A person sends the message, then says so here. */
final class Reminders
{
    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'email' => 'email', 'other' => 'a copied message'];

    /**
     * The message has already left, so this is recorded even if the debt or the list changed a moment ago.
     *
     * @param  int  $sen  the total the message was written for
     */
    public function sent(string $customer, int $tone, string $channel, string $message, int $sen, User $by): void
    {
        DB::transaction(function () use ($customer, $tone, $channel, $message, $sen, $by) {
            Company::lockForUpdate()->findOrFail(Tenant::id()); // a double click must not count twice
            $last = Reminder::where('customer', $customer)->latest('id')->first();
            if ($last?->kind === 'sent' && $last->user_id === $by->id && $last->message === $message && $last->created_at->gt(now()->subMinutes(5))) {
                return;
            }
            Reminder::create([
                'user_id' => $by->id, 'customer' => $customer, 'kind' => 'sent', 'tone' => $tone, 'channel' => $channel,
                'invoices' => (new Overdue)->numbers($customer), 'total_sen' => $sen, 'message' => $message,
            ]);
            $this->log($by, 'remind', "Reminded {$customer} about ".Money::format($sen).' by '.self::CHANNELS[$channel].' ('.strtolower(Reminder::TONES[$tone]).')');
        });
    }

    public function pause(string $customer, CarbonInterface $until, ?string $note, User $by): void
    {
        DB::transaction(function () use ($customer, $until, $note, $by) {
            $this->endPause($customer); // the new date counts, also when it is earlier
            Reminder::create(['user_id' => $by->id, 'customer' => $customer, 'kind' => 'pause', 'until' => $until, 'note' => $note]);
            $this->log($by, 'pause', "Paused reminders to {$customer} until {$until->format('d/m/Y')}".($note ? ": {$note}" : ''));
        });
    }

    public function resume(string $customer, User $by): void
    {
        DB::transaction(function () use ($customer, $by) {
            if ($this->endPause($customer)) {
                $this->log($by, 'pause', "Ended the pause for {$customer}");
            }
        });
    }

    public function contact(string $customer, ?string $phone, ?string $email, User $by): void
    {
        DB::transaction(function () use ($customer, $phone, $email, $by) {
            $contact = CustomerContact::updateOrCreate(['customer' => $customer], ['phone' => $phone, 'email' => $email]);
            if ($contact->wasRecentlyCreated || $contact->wasChanged()) {
                $this->log($by, 'contact', "Changed the contact details of {$customer}");
            }
        });
    }

    private function endPause(string $customer): bool
    {
        return Reminder::where(['customer' => $customer, 'kind' => 'pause'])->where('until', '>', today())->update(['until' => today()]) > 0;
    }

    private function log(User $by, string $action, string $summary): void
    {
        AuditLog::create(['user_id' => $by->id, 'action' => $action, 'summary' => $summary]);
    }
}
