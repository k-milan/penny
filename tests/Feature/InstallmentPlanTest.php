<?php

declare(strict_types=1);

use App\Enums\AccountType;
use App\Models\InstallmentPlan;
use App\Models\Transaction;
use Carbon\CarbonImmutable;

it('registers a credit card plan and posts each scheduled month once', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-01-30'));
    $fixture = InstallmentPlan::factory()->create(['next_due_on' => null]);
    $account = $fixture->account;
    $allocation = $fixture->allocation;

    $this->actingAs($account->user)
        ->post(route('accounts.installment-plans.store', $account), [
            'description' => 'Appliance',
            'amount' => '3405.43',
            'installment_count' => 3,
            'allocation_id' => $allocation->id,
            'first_due_on' => '2026-01-31',
        ])->assertRedirect(route('accounts.show', $account));

    $this->get(route('accounts.show', $account))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('installment_plans.0.next_due_on', '2026-01-31')
            ->where('installment_plans.0.posted_count', 0)
            ->where('installment_plans.0.payments.0.status', 'scheduled')
            ->where('installment_plans.0.payments.1.date', '2026-02-28')
        );

    $this->artisan('installments:post')->assertSuccessful();
    expect(Transaction::query()->count())->toBe(0)
        ->and($allocation->refresh()->availableBalance())->toBe('-10216.29');

    $this->travelTo(CarbonImmutable::parse('2026-03-01'));
    $this->artisan('installments:post')->assertSuccessful();
    $this->artisan('installments:post')->assertSuccessful();

    $plan = $account->installmentPlans()->latest('id')->firstOrFail();
    expect($plan->next_due_on?->toDateString())->toBe('2026-03-31')
        ->and($plan->posted_count)->toBe(2)
        ->and($account->refresh()->balance)->toBe('-6810.86')
        ->and($allocation->refresh()->balance)->toBe('-6810.86')
        ->and($allocation->availableBalance())->toBe('-10216.29')
        ->and($allocation->reservedPrincipal())->toBe('3405.43')
        ->and($plan->payments()->count())->toBe(2)
        ->and($plan->payments()->whereNotNull('transaction_id')->count())->toBe(2);

    $this->get(route('accounts.show', $account))
        ->assertInertia(fn ($page) => $page
            ->where('installment_plans.0.payments.0.status', 'posted')
            ->where('installment_plans.0.payments.0.amount', '3405.43')
            ->where('installment_plans.0.payments.2.status', 'scheduled')
            ->where('installment_plans.0.payments.2.date', '2026-03-31')
        );

    $this->travelTo(CarbonImmutable::parse('2026-04-01'));
    $this->artisan('installments:post')->assertSuccessful();

    expect($plan->refresh()->next_due_on)->toBeNull()
        ->and($plan->posted_count)->toBe(3)
        ->and($allocation->refresh()->reservedPrincipal())->toBe('0.00')
        ->and(Transaction::query()->oldest('date')->get()->map(fn (Transaction $transaction): string => $transaction->date->toDateString())->all())
        ->toBe(['2026-01-31', '2026-02-28', '2026-03-31']);
});

it('rejects another user’s allocation and non-card accounts', function (): void {
    $plan = InstallmentPlan::factory()->create();
    $foreignPlan = InstallmentPlan::factory()->create();
    $account = $plan->account;
    $payload = [
        'description' => 'Appliance',
        'amount' => '50.00',
        'installment_count' => 2,
        'allocation_id' => $foreignPlan->allocation_id,
        'first_due_on' => today()->toDateString(),
    ];

    $this->actingAs($account->user)
        ->post(route('accounts.installment-plans.store', $account), $payload)
        ->assertSessionHasErrors('allocation_id');

    $account->update(['type' => AccountType::Bank]);

    $this->post(route('accounts.installment-plans.store', $account), $payload)
        ->assertForbidden();
});

it('lets only the account owner stop future charges', function (): void {
    $plan = InstallmentPlan::factory()->create();
    $otherPlan = InstallmentPlan::factory()->create();
    $account = $plan->account;
    $url = route('accounts.installment-plans.stop', [$account, $plan]);

    $this->actingAs($otherPlan->account->user)->patch($url)->assertNotFound();
    $this->actingAs($account->user)->patch($url)->assertRedirect(route('accounts.show', $account));

    $this->travelTo($plan->first_due_on->addDay());
    $this->artisan('installments:post')->assertSuccessful();

    expect($plan->refresh()->next_due_on)->toBeNull()
        ->and($account->transactionAccounts()->count())->toBe(0);
});

it('defaults to today and posts the one-time fee only on the first installment', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-01-15'));
    $fixture = InstallmentPlan::factory()->create(['next_due_on' => null]);
    $account = $fixture->account;

    $this->actingAs($account->user)
        ->post(route('accounts.installment-plans.store', $account), [
            'description' => 'Appliance',
            'amount' => '3000.00',
            'installment_count' => 2,
            'allocation_id' => $fixture->allocation_id,
            'installment_fee' => '50.00',
            'monthly_interest' => '125.43',
        ])->assertRedirect(route('accounts.show', $account));

    $plan = $account->installmentPlans()->latest('id')->firstOrFail();
    expect($plan->first_due_on->toDateString())->toBe('2026-01-15');

    $this->artisan('installments:post')->assertSuccessful();
    expect($account->refresh()->balance)->toBe('-3175.43');

    $url = route('accounts.installment-plans.reschedule', [$account, $plan]);
    $this->patch($url, ['next_due_on' => '2026-01-15'])
        ->assertSessionHasErrors('next_due_on');
    $this->patch($url, ['next_due_on' => '2026-02-25'])
        ->assertRedirect(route('accounts.show', $account));

    $this->travelTo(CarbonImmutable::parse('2026-02-25'));
    $this->artisan('installments:post')->assertSuccessful();

    expect($account->refresh()->balance)->toBe('-6300.86')
        ->and($plan->refresh()->posted_count)->toBe(2)
        ->and($plan->last_posted_on?->toDateString())->toBe('2026-02-25')
        ->and($plan->payments()->orderBy('number')->pluck('amount')->all())->toBe(['3175.43', '3125.43']);
});

it('keeps the newly selected day of month after a shorter month', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-01-15'));
    $plan = InstallmentPlan::factory()->create();
    $account = $plan->account;

    $this->actingAs($account->user)
        ->patch(route('accounts.installment-plans.reschedule', [$account, $plan]), ['next_due_on' => '2026-01-31'])
        ->assertRedirect(route('accounts.show', $account));

    $this->travelTo(CarbonImmutable::parse('2026-03-01'));
    $this->artisan('installments:post')->assertSuccessful();

    expect($plan->refresh()->posted_count)->toBe(2)
        ->and($plan->last_posted_on?->toDateString())->toBe('2026-02-28')
        ->and($plan->next_due_on?->toDateString())->toBe('2026-03-31');
});

it('keeps principal separate by card and only spends fees and interest as charges post', function (): void {
    $plan = InstallmentPlan::factory()->create(['next_due_on' => today(), 'first_due_on' => today(), 'monthly_interest' => '5.00', 'installment_fee' => '10.00']);
    $account = $plan->account;
    $user = $account->user;
    $allocation = $plan->allocation;
    $allocation->update(['balance' => '2250.00']);
    $other = $user->accounts()->create(['name' => 'Second', 'type' => AccountType::CreditCard, 'balance' => '0.00']);
    foreach ([$account, $other] as $card) {
        InstallmentPlan::factory()->create(['allocation_id' => $allocation->id, 'account_id' => $card->id]);
    }
    InstallmentPlan::factory()->create();
    $this->actingAs($user)->get(route('allocations.index'))->assertInertia(fn ($page) => $page
        ->has('installmentReserves', 2)
        ->has('installmentReserves.0.plans', 2)
        ->where('installmentReserves.0.balance', '1500.00')
        ->where('installmentReserves.1.balance', '750.00')
        ->where('allocations.0.balance', '0.00'));
    app(App\Actions\PostDueInstallments::class)->handle($plan->id);
    expect($allocation->refresh()->availableBalance())->toBe('-15.00')
        ->and($allocation->reservedPrincipal())->toBe('2000.00');
    $this->patch(route('accounts.installment-plans.stop', [$account, $plan]))->assertRedirect();
    expect($allocation->refresh()->reservedPrincipal())->toBe('1500.00');
});

it('moves conversion credit and principal to a locked card reserve with exact final rounding', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-01-01'));
    $plan = InstallmentPlan::factory()->create(['amount' => '100.00', 'monthly_interest' => '5.00', 'first_due_on' => today(), 'next_due_on' => today()]);
    $card = $plan->account;
    $allocation = $plan->allocation;
    $credit = app(App\Actions\CreateTransaction::class)->handle($card->user, [
        'date' => today(), 'description' => 'Conversion credit',
        'accounts' => [['account_id' => $card->id, 'amount' => '299.99']],
        'allocations' => [['allocation_id' => $allocation->id, 'amount' => '299.99']],
    ]);
    app(App\Actions\PostDueInstallments::class)->handle($plan->id);
    app(App\Actions\LinkConversionCredit::class)->handle($plan, $credit->id);
    $reserve = App\Models\Allocation::withoutGlobalScope('spendable')->where('reserve_card_id', $card->id)->sole();
    expect($allocation->refresh()->availableBalance())->toBe('-5.00')
        ->and($reserve->balance)->toBe('199.99')
        ->and($card->refresh()->balance)->toBe('194.99')
        ->and($card->user->allocations()->find($reserve->id))->toBeNull()
        ->and($reserve->transactionAllocations()->count())->toBe(2);
    expect(fn () => app(App\Actions\DeleteTransaction::class)->handle($credit))->toThrow(Illuminate\Validation\ValidationException::class);
    $this->travelTo(CarbonImmutable::parse('2026-03-01'));
    app(App\Actions\PostDueInstallments::class)->handle($plan->id);
    expect($allocation->refresh()->balance)->toBe('-15.00')
        ->and($reserve->refresh()->balance)->toBe('0.00')
        ->and($card->refresh()->balance)->toBe('-15.00');
});

it('preserves a financed repayment including interest and tracks the unmatched remainder', function (): void {
    $plan = InstallmentPlan::factory()->create(['amount' => '100.00', 'monthly_interest' => '5.00', 'first_due_on' => today(), 'next_due_on' => today()]);
    $card = $plan->account;
    $allocation = $plan->allocation;
    $credit = app(App\Actions\CreateTransaction::class)->handle($card->user, [
        'date' => today(), 'description' => 'Financed credit',
        'accounts' => [['account_id' => $card->id, 'amount' => '314.00']],
        'allocations' => [['allocation_id' => $allocation->id, 'amount' => '314.00']],
    ]);
    app(App\Actions\LinkConversionCredit::class)->handle($plan, $credit->id, '-1.00');
    app(App\Actions\PostDueInstallments::class)->handle($plan->id);
    $reserves = app(App\Actions\GetInstallmentReserves::class)->handle($card->user);
    expect($allocation->refresh()->availableBalance())->toBe('0.00')
        ->and($reserves[0]['ledger_balance'])->toBe('209.00')
        ->and($reserves[0]['plans'][0]['difference'])->toBe('-1.00')
        ->and($plan->refresh()->chargeFor(3))->toBe('105.00');
});

it('reclassifies a settled conversion once without changing current balances or scheduling charges', function (): void {
    $fixture = InstallmentPlan::factory()->create(['next_due_on' => null]);
    $account = $fixture->account;
    $allocation = $fixture->allocation;
    $ids = [];
    $fields = [];
    foreach (['100.00', '-34.34', '-34.34', '-34.33'] as $index => $amount) {
        $tx = app(App\Actions\CreateTransaction::class)->handle($account->user, [
            'date' => today()->subMonths(max(0, 3 - $index)), 'description' => 'Settled',
            'accounts' => [['account_id' => $account->id, 'amount' => $amount]],
            'allocations' => [['allocation_id' => $allocation->id, 'amount' => $amount]],
        ]);
        $ids[] = $tx->id;
        array_push($fields, $tx->id, $tx->date->toDateString(), $tx->created_at->format('Y-m-d\TH:i:s'), $tx->description, $account->id, $amount, $allocation->id);
    }
    $action = app(App\Actions\ReconcileCompletedConversion::class);
    $credit = array_shift($ids);
    $action->handle($credit, $ids, 'invalid');
    expect($allocation->transactionAllocations()->count())->toBe(4);
    for ($i = 0; $i < 2; $i++) {
        $action->handle($credit, $ids, hash('sha256', implode('|', $fields)));
    }
    $plan = InstallmentPlan::query()->where('conversion_credit_id', $credit)->sole();
    expect($allocation->refresh()->balance)->toBe('-3.01')
        ->and($account->refresh()->balance)->toBe('-3.01')
        ->and($allocation->transactionAllocations()->orderBy('id')->get()->pluck('amount')->all())->toBe(['-1.01', '-1.01', '-0.99'])
        ->and($plan->payments()->count())->toBe(3)
        ->and($plan->next_due_on)->toBeNull()
        ->and($plan->remainingPrincipal())->toBe('0.00')
        ->and(App\Models\Allocation::withoutGlobalScope('spendable')->where('reserve_card_id', $account->id)->sole()->balance)->toBe('0.00');
});
