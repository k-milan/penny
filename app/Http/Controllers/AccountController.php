<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreateAccount;
use App\Actions\DeleteAccount;
use App\Actions\GenerateAccountShareTokenAction;
use App\Actions\SyncAccountOpeningBalanceItems;
use App\Actions\UpdateAccount;
use App\Enums\AccountType;
use App\Http\Requests\StoreAccountRequest;
use App\Http\Requests\UpdateAccountRequest;
use App\Http\Resources\AccountResource;
use App\Http\Resources\AllocationResource;
use App\Http\Resources\TransactionResource;
use App\Models\Account;
use App\Models\Allocation;
use App\Models\InstallmentPlan;
use App\Models\Transaction;
use App\Models\User;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final readonly class AccountController
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        assert($user instanceof User);

        $accounts = Account::query()
            ->where('user_id', $user->id)
            ->orderByDesc('is_pinned')
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'balance', 'share_token', 'is_pinned']);

        return Inertia::render('accounts/index', [
            'accounts' => $accounts->map(static fn (Account $a): array => [
                'id' => $a->id,
                'name' => $a->name,
                'type' => $a->type->value,
                'balance' => (string) $a->balance,
                'share_token' => $a->type === AccountType::Person ? $a->share_token : null,
                'is_pinned' => (bool) $a->is_pinned,
            ])->values()->all(),
        ]);
    }

    public function show(Request $request, Account $account, GenerateAccountShareTokenAction $generateShareToken): Response
    {
        $user = $request->user();
        assert($user instanceof User);

        if ($account->type === AccountType::Person) {
            $account = $generateShareToken->handle($account);
        }

        $accounts = Account::query()
            ->where('user_id', $user->id)
            ->orderBy('name')
            ->get();

        $allAllocations = Allocation::query()
            ->where('user_id', $user->id)
            ->orderBy('name')
            ->get();

        $unallocatedAllocationId = Allocation::query()
            ->where('user_id', $user->id)
            ->where('is_unallocated', true)
            ->value('id');

        return Inertia::render('accounts/show', [
            'account' => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type->value,
                'balance' => (string) $account->balance,
                'share_token' => $account->type === AccountType::Person ? $account->share_token : null,
            ],
            'accounts' => AccountResource::collection($accounts)->resolve(),
            'allocations' => AllocationResource::collection($allAllocations)->resolve(),
            'unallocated_allocation_id' => $unallocatedAllocationId !== null
                ? (int) $unallocatedAllocationId
                : null,
            'installment_today' => today()->toDateString(),
            'installment_plans' => $account->type === AccountType::CreditCard
                ? fn () => $account->installmentPlans()->with(['allocation', 'payments'])->latest('id')->get()
                    ->map(static fn (InstallmentPlan $plan): array => [
                        'id' => $plan->id,
                        'description' => $plan->description,
                        'allocation_name' => $plan->allocation->name,
                        'amount' => $plan->amount,
                        'reserved_principal' => $plan->remainingPrincipal(),
                        'conversion_credit_id' => $plan->conversion_credit_id,
                        'interest_in_credit' => (bool) $plan->interest_in_credit,
                        'installment_fee' => $plan->installment_fee,
                        'monthly_interest' => $plan->monthly_interest,
                        'monthly_charge' => $plan->monthlyCharge(),
                        'installment_count' => $plan->installment_count,
                        'posted_count' => $plan->posted_count,
                        'next_due_on' => $plan->next_due_on?->toDateString(),
                        'payments' => $plan->paymentSchedule(),
                        'legacy_posted_count' => max(0, $plan->posted_count - $plan->payments->count()),
                    ])->all()
                : [],
            'transactions' => Inertia::scroll(
                static function () use ($account): mixed {
                    $paginator = Transaction::query()
                        ->whereHas(
                            'transactionAccounts',
                            static fn ($q) => $q->where('account_id', $account->id)
                        )
                        ->with([
                            'transactionAccounts.account',
                            'transactionAllocations.allocation',
                        ])
                        ->orderByDesc('date')
                        ->orderByDesc('created_at')
                        ->orderByDesc('id')
                        ->paginate(20, ['*'], 'transactions');

                    return $paginator->through(
                        static fn (Transaction $t): array => (new TransactionResource($t))->resolve(request())
                    );
                }
            ),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('accounts/create', [
            'types' => self::accountTypeOptions(),
        ]);
    }

    public function store(StoreAccountRequest $request, CreateAccount $action): RedirectResponse
    {
        $user = $request->user();
        assert($user instanceof User);

        /** @var array{name: string, type: AccountType, initial_balance?: float|int|string|null} $data */
        $data = $request->validated();
        $initial = $data['initial_balance'] ?? null;
        $action->handle($user, [
            'name' => $data['name'],
            'type' => $data['type'],
            'initial_balance' => is_numeric($initial) ? (string) $initial : null,
        ]);

        return redirect()->route('accounts.index')
            ->with('success', 'Account created.');
    }

    public function edit(Account $account): Response
    {
        $transactionTotal = (string) $account->transactionAccounts()->sum('amount');

        return Inertia::render('accounts/edit', [
            'account' => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type->value,
                'balance' => (string) $account->balance,
                'opening_balance' => bcsub((string) $account->balance, $transactionTotal, 2),
                'opening_balance_items' => $account->openingBalanceItems()
                    ->orderBy('id')
                    ->get(['description', 'amount'])
                    ->map(static fn ($item): array => [
                        'description' => $item->description,
                        'amount' => (string) $item->amount,
                    ])
                    ->all(),
            ],
            'types' => self::accountTypeOptions(),
        ]);
    }

    public function update(UpdateAccountRequest $request, Account $account, UpdateAccount $action, SyncAccountOpeningBalanceItems $syncOpeningBalanceItems): RedirectResponse
    {
        $attributes = $request->validated();
        $openingBalanceItems = $attributes['opening_balance_items'] ?? null;
        unset($attributes['opening_balance_items']);

        $action->handle($account, $attributes);

        if (is_array($openingBalanceItems)) {
            $syncOpeningBalanceItems->handle(
                $account,
                array_map(
                    static fn (array $item): array => [
                        'description' => (string) $item['description'],
                        'amount' => bcadd('0.00', (string) $item['amount'], 2),
                    ],
                    $openingBalanceItems,
                ),
            );
        }

        return redirect()->route('accounts.index')
            ->with('success', 'Account updated.');
    }

    public function destroy(Account $account, DeleteAccount $action): RedirectResponse
    {
        try {
            $action->handle($account);
        } catch (DomainException $e) {
            return redirect()
                ->route('accounts.index')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('accounts.index')
            ->with('success', 'Account deleted.');
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private static function accountTypeOptions(): array
    {
        return array_map(
            static fn (AccountType $t): array => [
                'value' => $t->value,
                'label' => match ($t) {
                    AccountType::Cash => 'Cash',
                    AccountType::Bank => 'Bank',
                    AccountType::CreditCard => 'Credit card',
                    AccountType::Person => 'Person',
                },
            ],
            AccountType::cases(),
        );
    }
}
