<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\AccountType;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('create_installment_plan')]
#[Description('Register a monthly installment plan for your credit card and allocation. The first due date defaults to today. Creating a plan reserves all scheduled principal from the selected allocation without posting a card charge. For conversions include conversion_credit_id for the existing credit on that allocation.')]
#[IsDestructive(false)]
final class CreateInstallmentPlan extends InstallmentTool
{
    public function handle(Request $request): Response
    {
        $user = $this->user($request);
        /** @var array{account_id: int} $accountData */
        $accountData = $request->validate(['account_id' => ['required', 'integer', 'min:1']]);
        $account = $user->accounts()->where('type', AccountType::CreditCard)->find($accountData['account_id']);
        if ($account === null) {
            throw ValidationException::withMessages(['account_id' => 'Credit card account not found.']);
        }

        $data = $this->validatePlan($user, $request->all() + ['first_due_on' => today()->toDateString()]);
        $plan = \Illuminate\Support\Facades\DB::transaction(function () use ($account, $data) {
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

        return $this->jsonResponse(['installment_plan' => $this->planData($plan)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'conversion_credit_id' => $schema->integer()->min(1)->description('For conversions, supply the existing card credit transaction ID to move principal out of the selected allocation.'),
            'account_id' => $schema->integer()->min(1)->required(),
            'first_due_on' => $schema->string()->description('First posting date, YYYY-MM-DD. Defaults to today.'),
            ...$this->planSchema($schema, true),
        ];
    }
}
