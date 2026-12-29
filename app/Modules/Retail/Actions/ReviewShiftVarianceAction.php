<?php

declare(strict_types=1);

namespace App\Modules\Retail\Actions;

use App\Models\User;
use App\Modules\CashControl\Actions\RecordCashTransactionAction;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\CashControl\Models\CashTransaction;
use App\Modules\Platform\Actions\AllocateDocumentNumber;
use App\Modules\Platform\Actions\ApprovalRecordTransition;
use App\Modules\Platform\Actions\ApproveRequest;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Actions\RejectRequest;
use App\Modules\Platform\Enums\ApprovalState;
use App\Modules\Platform\Models\ApprovalRecord;
use App\Modules\Platform\Models\CashDrawer;
use App\Modules\Retail\Enums\ShiftState;
use App\Modules\Retail\Models\CashMovement;
use App\Modules\Retail\Models\PosShift;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Manager review, recount, and final closure (`docs/32` §13-§14).
 *
 * Separation of duties is enforced here rather than in the UI: a cashier may
 * not approve their own variance, regardless of permission, unless an explicit
 * exceptional grant exists.
 */
final class ReviewShiftVarianceAction
{
    /**
     * Return a submitted shift to the cashier for a controlled recount.
     */
    public function requestRecount(User $reviewer, PosShift $shift, ApprovalRecord $approval, string $reason, int $expectedLockVersion): PosShift
    {
        abort_unless(Auth::id() === $reviewer->id, 403, 'Reviewer identity does not match the authenticated session.');

        return DB::transaction(function () use ($reviewer, $shift, $approval, $reason, $expectedLockVersion): PosShift {
            $shift = $this->lockForReview($shift, $expectedLockVersion);
            /** @var ShiftState $state */
            $state = $shift->getAttribute('status');

            if ($state !== ShiftState::VarianceReview && $state !== ShiftState::ClosingSubmitted) {
                throw new InvalidArgumentException(__('Only a submitted shift can be returned for recount.'));
            }

            if (trim($reason) === '') {
                throw new InvalidArgumentException(__('A recount request requires a reason.'));
            }

            $this->assertNotOwnShift($reviewer, $shift);

            $approval = $this->pendingApproval($shift, $approval);
            app(RejectRequest::class)->execute(
                $approval,
                (string) $shift->getAttribute('lock_version'),
                $reason,
                $this->approvalHash($shift),
            );

            $before = $shift->only(['status', 'lock_version']);
            try {
                $shift->update([
                    'status' => ShiftState::Open->value,
                    'submitted_at' => null,
                    'closing_cash' => null,
                    'recount_count' => (int) $shift->getAttribute('recount_count') + 1,
                    'lock_version' => (int) $shift->getAttribute('lock_version') + 1,
                ]);

                $this->audit('request_shift_recount', $shift, $before, $reviewer, ['reason' => $reason]);
            } catch (\Throwable $exception) {
                throw new InvalidArgumentException('Recount post-decision failure: '.$exception::class.' '.$exception->getMessage(), previous: $exception);
            }

            return $shift;
        });
    }

    /**
     * Approve the variance and close the shift immutably. With `$direct` (owner decision 2026-12-02,
     * approvals removed) the blind close itself closes the shift: no manager review and no
     * cashier/reviewer separation. The variance, treasury transfer and audit trail are unchanged.
     */
    public function approveAndClose(User $reviewer, PosShift $shift, ApprovalRecord $approval, int $expectedLockVersion, ?string $note = null, bool $direct = false): PosShift
    {
        abort_unless(Auth::id() === $reviewer->id, 403);

        return DB::transaction(function () use ($reviewer, $shift, $approval, $expectedLockVersion, $note, $direct): PosShift {
            $shift = $this->lockForReview($shift, $expectedLockVersion);
            /** @var ShiftState $state */
            $state = $shift->getAttribute('status');

            if ($state->isTerminal()) {
                throw new InvalidArgumentException(__('This shift is already closed.'));
            }

            if ($state === ShiftState::Open) {
                throw new InvalidArgumentException(__('This shift has not been submitted for closing.'));
            }

            if (! $direct) {
                $this->assertNotOwnShift($reviewer, $shift);
            }

            $treasuryAccount = $this->treasuryAccount($shift);
            $transferAmount = $this->transferAmount($shift);

            $approval = $this->pendingApproval($shift, $approval);
            if ($direct) {
                app(ApprovalRecordTransition::class)->execute(record: $approval, state: ApprovalState::Approved, event: 'approval_approved', attributes: ['approver_id' => $reviewer->id, 'decision_note' => __('Posted directly.'), 'decided_at' => now()], expectedSourceVersion: $approval->source_version, expectedSourceHash: $approval->source_hash);
            } else {
                app(ApproveRequest::class)->execute(
                    $approval,
                    (string) $shift->getAttribute('lock_version'),
                    $this->approvalHash($shift),
                    $note,
                );
            }

            $before = $shift->only(['status', 'closing_document_number', 'lock_version']);
            $shift->update([
                'status' => ShiftState::Closed->value,
                'closed_at' => now(),
                'closed_by' => $reviewer->id,
                // These fields are a closure snapshot only. ApprovalRecord is
                // the decision authority and is linked below.
                'variance_approved_by' => $reviewer->id,
                'variance_approved_at' => now(),
                'variance_approval_note' => $note,
                'closing_document_number' => $this->allocateClosingNumber((int) $shift->getAttribute('branch_id')),
                'lock_version' => (int) $shift->getAttribute('lock_version') + 1,
            ]);

            if (bccomp($transferAmount, '0', 4) > 0) {
                app(RecordCashTransactionAction::class)->execute(
                    $reviewer,
                    $treasuryAccount,
                    $transferAmount,
                    'shift_treasury_transfer',
                    __('POS shift cash transferred to treasury'),
                    'pos-shift:'.$shift->getKey().':treasury-transfer',
                    sourceType: PosShift::class,
                    sourceId: (int) $shift->getKey(),
                    reference: (string) $shift->getAttribute('closing_document_number'),
                    ability: $direct ? 'shifts_cash_movements.submit' : 'shifts_cash_movements.approve',
                );
            }

            DB::table('active_pos_shift_assignments')->where('shift_id', $shift->getKey())->delete();

            $this->audit('close_shift', $shift, $before, $reviewer, [
                'closing_document_number' => $shift->getAttribute('closing_document_number'),
                'note' => $note,
                'direct_post' => $direct,
            ]);

            return $shift;
        });
    }

    private function treasuryAccount(PosShift $shift): CashAccount
    {
        $drawer = CashDrawer::query()->lockForUpdate()->findOrFail((int) $shift->getAttribute('cash_drawer_id'));
        $accountId = (int) $drawer->getAttribute('treasury_cash_account_id');
        $account = $accountId > 0 ? CashAccount::query()->lockForUpdate()->find($accountId) : null;

        if ($account === null
            || $account->getAttribute('status') !== 'active'
            || $account->getAttribute('type') !== 'cash'
            || (int) $account->getAttribute('company_id') !== (int) $drawer->getAttribute('company_id')
            || strtoupper((string) $account->getAttribute('currency_code')) !== strtoupper((string) $shift->getAttribute('currency_code'))) {
            throw new InvalidArgumentException(__('Shift closing requires an active treasury cash account for the same company and currency.'));
        }

        return $account;
    }

    /** @return numeric-string */
    private function transferAmount(PosShift $shift): string
    {
        $openingDeductedFromTreasury = CashTransaction::query()
            ->where('idempotency_key', 'pos-shift:'.$shift->getKey().':opening-float')
            ->exists();

        if ($openingDeductedFromTreasury) {
            $counted = bcadd((string) $shift->getAttribute('closing_cash'), '0', 4);
        } else {
            // Backward compatibility for shifts opened before opening floats were deducted from treasury.
            $counted = bcsub((string) $shift->getAttribute('closing_cash'), (string) $shift->getAttribute('opening_cash'), 4);
        }

        $counted = bccomp($counted, '0', 4) > 0 ? $counted : '0.0000';
        $safeDeposits = (string) CashMovement::query()
            ->where('shift_id', $shift->getKey())
            ->where('movement_type', CashMovement::TYPE_SAFE_DEPOSIT)
            ->where('amount', '<', 0)
            ->sum('amount');

        return bcadd($counted, bcsub('0', $safeDeposits, 4), 4);
    }

    /** Maker/checker remains mandatory while the zero-variance rule is owner-blocked. */
    private function assertNotOwnShift(User $reviewer, PosShift $shift): void
    {
        if ((int) $shift->getAttribute('cashier_id') !== $reviewer->id || $reviewer->canBypassShiftCloseApproval()) {
            return;
        }

        // docs/32 §13 — the cashier cannot review their own variance unless an
        // explicit exceptional permission exists.
        throw new AuthorizationException(__('A cashier cannot approve their own shift variance.'));
    }

    private function lockForReview(PosShift $shift, int $expectedLockVersion): PosShift
    {
        $locked = PosShift::query()->lockForUpdate()->findOrFail((int) $shift->getKey());

        // Stale-version protection (docs/32 §16): a reviewer acting on a stale
        // page must not overwrite a decision made in between.
        if ((int) $locked->getAttribute('lock_version') !== $expectedLockVersion) {
            throw ValidationException::withMessages([
                'lock_version' => __('This shift changed since it was loaded. Reload and review the current figures.'),
            ]);
        }

        return $locked;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $metadata
     */
    private function audit(string $event, PosShift $shift, array $before, User $actor, array $metadata): void
    {
        app(RecordAuditEvent::class)->execute(
            category: 'retail',
            event: $event,
            source: $shift,
            before: $before,
            after: $shift->only(['status', 'closing_document_number', 'lock_version']),
            branchId: $shift->getAttribute('branch_id'),
            storeId: $shift->getAttribute('store_id'),
            metadata: $metadata + ['actor_id' => $actor->id],
        );
    }

    private function allocateClosingNumber(int $branchId): string
    {
        return app(AllocateDocumentNumber::class)->executeForBranch('shift_close', $branchId);
    }

    private function pendingApproval(PosShift $shift, ApprovalRecord $approval): ApprovalRecord
    {
        if ((int) $shift->getAttribute('variance_approval_record_id') !== (int) $approval->getKey()) {
            throw new InvalidArgumentException(__('This approval request does not belong to the shift being reviewed.'));
        }

        return ApprovalRecord::query()->whereKey($approval->getKey())
            ->where('source_type', 'pos_shifts')->where('source_id', (string) $shift->getKey())
            ->where('requested_action', 'approve_close')->where('approval_state', ApprovalState::Pending->value)
            ->lockForUpdate()->firstOrFail();
    }

    private function approvalHash(PosShift $shift): string
    {
        return hash('sha256', implode('|', [
            $shift->getKey(),
            $shift->getAttribute('status')->value,
            $shift->getAttribute('lock_version'),
            $shift->getAttribute('closing_cash'),
            $shift->getAttribute('submitted_at')?->format('c'),
        ]));
    }
}
