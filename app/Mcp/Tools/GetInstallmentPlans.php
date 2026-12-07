<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\InstallmentPlan;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_installment_plans')]
#[Description('Read your installment plans and their posted and upcoming payments. Optionally filter by card account ID or installment plan ID.')]
#[IsReadOnly]
final class GetInstallmentPlans extends InstallmentTool
{
    public function handle(Request $request): Response
    {
        $user = $this->user($request);
        /** @var array{account_id?: int, plan_id?: int} $filters */
        $filters = $request->validate([
            'account_id' => ['sometimes', 'integer', 'min:1'],
            'plan_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = $this->plans($user)->with(['account', 'allocation', 'payments'])->latest('id');

        if (isset($filters['account_id'])) {
            $query->where('account_id', $filters['account_id']);
        }
        if (isset($filters['plan_id'])) {
            $query->whereKey($filters['plan_id']);
        }

        return $this->jsonResponse([
            'installment_plans' => $query->get()->map(fn (InstallmentPlan $plan): array => $this->planData($plan))->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'account_id' => $schema->integer()->min(1),
            'plan_id' => $schema->integer()->min(1),
        ];
    }
}
