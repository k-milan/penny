<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete_installment_plan')]
#[Description('Permanently delete one installment plan and cancel all future postings for it. Releases the remaining reserve and preserves posted transactions.')]
#[IsDestructive]
final class DeleteInstallmentPlan extends InstallmentTool
{
    public function handle(Request $request): Response
    {
        $user = $this->user($request);
        $id = $this->planId($request);

        DB::transaction(function () use ($user, $id): void {
            $plan = $this->requirePlan($this->plans($user)->lockForUpdate(), $id);
            if ($plan->conversion_credit_id !== null) {
                throw \Illuminate\Validation\ValidationException::withMessages(['plan_id' => 'Reconcile the linked credit before deleting this plan.']);
            }
            $plan->delete();
        }, attempts: 3);

        return $this->jsonResponse(['deleted_installment_plan_id' => $id]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['plan_id' => $schema->integer()->min(1)->required()];
    }
}
