<?php

declare(strict_types=1);

use App\Actions\PostDueInstallments;
use App\Mcp\Servers\PennyServer;
use App\Mcp\Tools\CreateInstallmentPlan;
use App\Mcp\Tools\DeleteInstallmentPlan;
use App\Mcp\Tools\EditInstallmentPlan;
use App\Mcp\Tools\GetInstallmentPlans;
use App\Mcp\Tools\RecordInstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\Transaction;
use Carbon\CarbonImmutable;

it('creates, reads, edits and deletes an installment plan without altering posted payments', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-07'));
    $fixture = InstallmentPlan::factory()->create(['next_due_on' => null]);
    $account = $fixture->account;
    $user = $account->user;

    PennyServer::actingAs($user)->tool(CreateInstallmentPlan::class, [
        'account_id' => $account->id,
        'allocation_id' => $fixture->allocation_id,
        'description' => 'Appliance',
        'amount' => '100.00',
        'installment_count' => 3,
        'installment_fee' => '15.00',
        'monthly_interest' => '5.00',
    ])->assertOk()->assertSee(['Appliance', '120.00']);

    $plan = $account->installmentPlans()->latest('id')->firstOrFail();
    expect($plan->first_due_on->toDateString())->toBe('2026-12-07')
        ->and(Transaction::query()->count())->toBe(0);

    app(PostDueInstallments::class)->handle();
    PennyServer::actingAs($user)->tool(GetInstallmentPlans::class, ['plan_id' => $plan->id])
        ->assertOk()->assertSee(['Appliance', 'posted', '120.00', 'scheduled', '105.00']);
    PennyServer::actingAs($user)->tool(EditInstallmentPlan::class, [
        'plan_id' => $plan->id,
        'amount' => '110.00',
        'next_due_on' => '2027-01-20',
        'installment_count' => 4,
    ])->assertOk()->assertSee(['2027-01-20', '2027-03-20', '115.00', '120.00']);
    PennyServer::actingAs($user)->tool(EditInstallmentPlan::class, ['plan_id' => $plan->id, 'installment_fee' => '25.00'])->assertHasErrors();
    PennyServer::actingAs($user)->tool(EditInstallmentPlan::class, ['plan_id' => $plan->id, 'installment_count' => 1])->assertHasErrors();

    PennyServer::actingAs($user)->tool(App\Mcp\Tools\GetAllocations::class)->assertOk()->assertSee(['installment_reserves', '330.00', '-450.00']);
    PennyServer::actingAs($user)->tool(DeleteInstallmentPlan::class, ['plan_id' => $plan->id])->assertOk();
    expect($fixture->allocation->refresh()->reservedPrincipal())->toBe('0.00');
    PennyServer::actingAs($user)->tool(GetInstallmentPlans::class, ['plan_id' => $plan->id])->assertOk()->assertDontSee('Appliance');
    expect($account->refresh()->balance)->toBe('-120.00')
        ->and($fixture->allocation->refresh()->balance)->toBe('-120.00')
        ->and(Transaction::query()->count())->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2027-04-01'));
    expect(app(PostDueInstallments::class)->handle())->toBe(0);
});

it('rejects foreign plans, accounts and allocations', function (): void {
    $plan = InstallmentPlan::factory()->create(['description' => 'Private installment']);
    $other = InstallmentPlan::factory()->create();
    $user = $other->account->user;
    $payload = [
        'account_id' => $other->account_id,
        'allocation_id' => $plan->allocation_id,
        'description' => 'Invalid',
        'amount' => '100.00',
        'installment_count' => 3,
    ];

    PennyServer::actingAs($user)->tool(GetInstallmentPlans::class)->assertOk()->assertDontSee('Private installment');
    PennyServer::actingAs($user)->tool(CreateInstallmentPlan::class, $payload)->assertHasErrors();
    PennyServer::actingAs($user)->tool(CreateInstallmentPlan::class, [
        ...$payload,
        'account_id' => $plan->account_id,
        'allocation_id' => $other->allocation_id,
    ])->assertHasErrors();
    PennyServer::actingAs($user)->tool(EditInstallmentPlan::class, ['plan_id' => $plan->id, 'description' => 'Invalid'])->assertHasErrors();
    PennyServer::actingAs($user)->tool(DeleteInstallmentPlan::class, ['plan_id' => $plan->id])->assertHasErrors();
    expect($plan->refresh()->description)->toBe('Private installment');
});

it('backfills an earlier first charge once and keeps all future dates', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-07'));
    $plan = InstallmentPlan::factory()->create([
        'first_due_on' => '2027-01-01',
        'next_due_on' => '2027-01-01',
        'installment_count' => 11,
        'amount' => '3040.00',
        'monthly_interest' => '365.43',
    ]);
    $arguments = ['plan_id' => $plan->id, 'date' => '2026-12-01'];

    PennyServer::actingAs(InstallmentPlan::factory()->create()->account->user)
        ->tool(RecordInstallmentPayment::class, $arguments)->assertHasErrors();
    PennyServer::actingAs($plan->account->user)
        ->tool(RecordInstallmentPayment::class, $arguments)->assertOk()->assertSee(['3405.43', '2026-12-01', 'posted']);
    PennyServer::actingAs($plan->account->user)
        ->tool(RecordInstallmentPayment::class, $arguments)->assertOk();

    expect(Transaction::query()->count())->toBe(1)
        ->and($plan->account->refresh()->balance)->toBe('-3405.43')
        ->and($plan->allocation->refresh()->balance)->toBe('-3405.43')
        ->and($plan->refresh()->posted_count)->toBe(1)
        ->and($plan->installment_count)->toBe(12)
        ->and($plan->next_due_on?->toDateString())->toBe('2027-01-01')
        ->and($plan->paymentSchedule()[11]['date'])->toBe('2027-11-01');

    $this->travelTo(CarbonImmutable::parse('2027-01-01'));
    expect(app(PostDueInstallments::class)->handle())->toBe(1)
        ->and($plan->refresh()->posted_count)->toBe(2)
        ->and($plan->payments()->orderBy('number')->pluck('number')->all())->toBe([1, 2]);
});
