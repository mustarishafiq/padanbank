<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Membership;
use App\Models\Pairing;
use App\Models\SplitAlert;
use App\Support\Role;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CompanyController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $mine = $user->memberships()->where('active', true)->with('company')->orderBy('id')->get();

        return Inertia::render('Companies', [
            'can_add' => $mine->contains(fn (Membership $m) => $m->role === Role::Admin),
            // No query crosses companies. Each one is opened in turn, with the same separation.
            'companies' => $mine->map(fn (Membership $m) => Tenant::run($m->company_id, fn () => [
                'id' => $m->company_id, 'name' => $m->company->name, 'role' => $m->role->label(),
                'flow' => DashboardController::flow(),
                'to_approve' => $m->role->canApprove() ? Pairing::where('status', 'pending')->where('requested_by', '!=', $user->id)->count() : 0,
                'to_check' => SplitAlert::checkableBy($user)->count(),
                'owed_sen' => (int) DB::table('invoices')->sum('balance_sen'),
            ])),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->memberships()->where(['active' => true, 'role' => Role::Admin])->exists(), 403);
        $data = $request->validate(['name' => 'required|string|max:80'], ['name.*' => 'Enter a company name of up to 80 characters.']);

        $company = DB::transaction(function () use ($data, $request) {
            $company = Company::create($data);
            $company->memberships()->create(['user_id' => $request->user()->id, 'role' => Role::Admin]);
            Tenant::run($company->id, fn () => AuditLog::create(['user_id' => $request->user()->id, 'action' => 'company', 'summary' => "Created company {$company->name}"]));

            return $company;
        });
        $request->session()->put('company_id', $company->id);

        return redirect('/upload')->with('notice', "{$company->name} is ready. Start with your invoice list.");
    }

    public function choose(Request $request, int $id): RedirectResponse
    {
        $membership = $request->user()->memberships()->where(['company_id' => $id, 'active' => true])->with('company')->first();
        abort_unless((bool) $membership, 404);
        $request->session()->put('company_id', $id);

        return redirect('/')->with('notice', "Now in {$membership->company->name}.");
    }
}
