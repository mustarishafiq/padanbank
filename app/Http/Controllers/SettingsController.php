<?php

namespace App\Http\Controllers;

use App\Actions\Settings;
use App\Models\Company;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class SettingsController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Settings', [
            'settings' => Company::current()->only('approval_limit_sen', 'split_needs_approval', 'split_days', 'split_near_percent', 'write_off_limit_sen', 'set_aside_reasons'),
            'approvers' => User::whereHas('memberships', fn ($m) => $m->where(['company_id' => Tenant::id(), 'active' => true])->whereIn('role', ['supervisor', 'admin']))->count(),
            'ranges' => ['days' => Settings::DAYS, 'near' => Settings::NEAR, 'write_off' => Settings::MAX_WRITE_OFF],
        ]);
    }

    /** Each form sends only its own settings. */
    public function save(Request $request, Settings $settings): RedirectResponse
    {
        $data = $request->validate([
            'approval_limit' => 'sometimes|required|string|max:20',
            'write_off_limit' => 'sometimes|required|string|max:20',
            'split_needs_approval' => 'sometimes|required|boolean',
            'split_days' => 'sometimes|required|integer|between:'.implode(',', Settings::DAYS),
            'split_near_percent' => 'sometimes|required|integer|between:'.implode(',', Settings::NEAR),
            'set_aside_reasons' => 'sometimes|required|array|list|min:1|max:12',
            'set_aside_reasons.*' => 'required|string|max:60|distinct:ignore_case',
        ], [
            'approval_limit.*' => 'Enter an amount, for example 5,000.00.', 'write_off_limit.*' => 'Enter an amount, for example 2.00.',
            'split_days.*' => 'Choose '.implode(' to ', Settings::DAYS).' days.', 'split_near_percent.*' => 'Choose '.implode(' to ', Settings::NEAR).'%.',
            'set_aside_reasons.*.distinct' => 'Two reasons are the same.', 'set_aside_reasons.*.*' => 'Each reason needs a name of up to 60 characters.',
            'set_aside_reasons.*' => 'Keep 1 to 12 reasons.',
        ]);
        $new = [];
        if (isset($data['approval_limit'])) {
            $new['approval_limit_sen'] = $this->money('approval_limit', $data['approval_limit'], 1, PHP_INT_MAX, 'Enter an amount above zero, for example 5,000.00.');
        }
        if (isset($data['write_off_limit'])) {
            $new['write_off_limit_sen'] = $this->money('write_off_limit', $data['write_off_limit'], 0, Settings::MAX_WRITE_OFF, 'Enter an amount from 0 to '.Money::format(Settings::MAX_WRITE_OFF).'.');
        }
        foreach (['split_days', 'split_near_percent'] as $key) {
            if (isset($data[$key])) {
                $new[$key] = (int) $data[$key];
            }
        }
        if (isset($data['split_needs_approval'])) {
            $new['split_needs_approval'] = (bool) $data['split_needs_approval'];
        }
        if (isset($data['set_aside_reasons'])) {
            $new['set_aside_reasons'] = $data['set_aside_reasons'];
        }
        $settings->save($new, $request->user());

        return back()->with('notice', match (array_keys($new)) {
            ['approval_limit_sen'] => 'Payments of '.Money::format($new['approval_limit_sen']).' or more now need two people.',
            ['split_needs_approval'] => $new['split_needs_approval'] ? 'Possible split payments now need two people.' : 'Possible split payments now show a warning only.',
            default => 'Settings saved.',
        });
    }

    private function money(string $field, string $text, int $min, int $max, string $message): int
    {
        try {
            $sen = Money::parse($text);
        } catch (InvalidArgumentException) {
            $sen = -1;
        }

        return $sen >= $min && $sen <= $max ? $sen : throw ValidationException::withMessages([$field => $message]);
    }
}
