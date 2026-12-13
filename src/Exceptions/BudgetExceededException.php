<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Exceptions;

use Padosoft\LaravelAiFinOps\Data\PolicyDecision;
use Padosoft\LaravelAiFinOps\Enums\BlockKind;
use Padosoft\LaravelAiFinOps\Enums\PolicyAction;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Thrown when enforcement blocks a call. Extends HttpException so Laravel renders
 * the configured status (default 402 Payment Required) for HTTP consumers, while
 * still aborting the AI call when thrown from the pre-flight hook.
 *
 * 2.0 — the caller can tell a governance block from a provider error and act on it
 * (no provider fallback, a clear message): `$e->kind` says why (budget, kill switch,
 * policy, approval, guardrail), plus the budget/policy/approval ids and the tenant
 * the call was attributed to. It is never a laravel/ai FailoverableException, so
 * laravel/ai does not fail over to another provider on it.
 */
class BudgetExceededException extends HttpException
{
    public readonly BlockKind $kind;

    public function __construct(
        public readonly string $blockReason = 'AI budget/policy block',
        public readonly ?int $budgetId = null,
        ?Throwable $previous = null,
        ?BlockKind $kind = null,
        public readonly string|int|null $tenantId = null,
        public readonly ?int $policyId = null,
        public readonly ?int $approvalId = null,
    ) {
        $this->kind = $kind ?? ($budgetId !== null ? BlockKind::Budget : BlockKind::Policy);

        $status = (int) config('ai-finops.block_status', 402);

        // Use a generic HTTP message to avoid leaking budget names or tenant IDs to callers.
        // The detailed reason is available via $this->blockReason for internal logging.
        parent::__construct($status, 'AI spend limit reached', $previous, [], 0);
    }

    public static function fromDecision(PolicyDecision $decision, string|int|null $tenantId = null): self
    {
        return new self(
            blockReason: $decision->reason,
            budgetId: $decision->budgetId,
            kind: self::kindOf($decision),
            tenantId: $tenantId,
            policyId: $decision->policyId,
            approvalId: $decision->approvalId,
        );
    }

    public function isBudget(): bool
    {
        return $this->kind === BlockKind::Budget;
    }

    public function isKillSwitch(): bool
    {
        return $this->kind === BlockKind::KillSwitch;
    }

    private static function kindOf(PolicyDecision $decision): BlockKind
    {
        return match (true) {
            $decision->action === PolicyAction::RequireApproval => BlockKind::Approval,
            $decision->budgetId !== null => BlockKind::Budget,
            $decision->policyId !== null => BlockKind::Policy,
            str_contains($decision->reason, 'kill switch') => BlockKind::KillSwitch,
            str_starts_with($decision->reason, 'guardrail') => BlockKind::Guardrail,
            default => BlockKind::Policy,
        };
    }
}
