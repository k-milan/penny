<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\RescheduleInstallmentPlanRequest;
use App\Http\Requests\StoreInstallmentPlanRequest;
use App\Models\Account;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InstallmentPlanController
{
    public function store(StoreInstallmentPlanRequest $request, Account $account): RedirectResponse
    {
        $data = $request->validated();
        $plan = DB::transaction(function () use ($account, $data) {
            $creditId = $data['conversion_credit_id'] ?? null;
            unset($data['conversion_credit_id']);
            $plan = $account->installmentPlans()->create([
                ...$data,
                'installment_fee' => $data['installment_fee'] ?? '0.00',
                'monthly_interest' => $data['monthly_interest'] ?? '0.00',
                'next_due_on' => $data['first_due_on'],
            ]);
            if ($creditId !== null) {
                app(\App\Actions\LinkConversionCredit::class)->handle($plan, (int) $creditId);
            }

            return $plan->refresh();
        });

        return to_route('accounts.show', $account)->with('success', 'Installment plan added.');
    }

    public function reschedule(RescheduleInstallmentPlanRequest $request, Account $account, int $installmentPlan): RedirectResponse
    {
        $date = CarbonImmutable::parse($request->string('next_due_on')->toString());

        DB::transaction(function () use ($account, $installmentPlan, $date): void {
            $plan = $account->installmentPlans()->lockForUpdate()->findOrFail($installmentPlan);

            if ($plan->next_due_on === null) {
                throw ValidationException::withMessages(['next_due_on' => 'This installment plan is no longer active.']);
            }

            $lastPosted = $plan->last_posted_on;
            if ($lastPosted === null && $plan->posted_count > 0) {
                $lastPosted = $plan->first_due_on->addMonthsNoOverflow($plan->posted_count - 1);
            }

            if ($lastPosted !== null && $date->lessThanOrEqualTo($lastPosted)) {
                throw ValidationException::withMessages(['next_due_on' => 'Choose a date after the last posted charge.']);
            }

            $plan->update([
                'next_due_on' => $date,
                'schedule_day' => $date->day,
            ]);
        }, attempts: 3);

        return to_route('accounts.show', $account)->with('success', 'Installment dates updated.');
    }

    public function stop(Account $account, int $installmentPlan): RedirectResponse
    {
        $plan = $account->installmentPlans()->findOrFail($installmentPlan);
        if ($plan->conversion_credit_id !== null) {
            throw ValidationException::withMessages(['plan_id' => 'Reconcile the linked credit before stopping this plan.']);
        }
        $plan->update(['next_due_on' => null]);

        return to_route('accounts.show', $account)->with('success', 'Future installments stopped.');
    }
}
