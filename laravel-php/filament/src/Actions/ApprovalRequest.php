<?php

namespace Filament\Actions;

use Carbon\CarbonImmutable;

class ApprovalRequest
{
    public function __construct(
        public readonly string $id,
        private readonly Approval $approval,
    ) {}

    /** @return array<array-key, mixed> */
    public function getInput(): array
    {
        return $this->approval->reviewableInput($this->id);
    }

    /** @return 'pending' | 'approved' | 'rejected' | 'changesRequested' */
    public function getStatus(): string
    {
        /** @var 'approved' | 'rejected' | 'changesRequested' | null $decision */
        $decision = $this->approval->round($this->id)->decision;

        return $decision ?? 'pending';
    }

    public function isSuperseded(): bool
    {
        return $this->approval->round($this->id)->superseded_at !== null;
    }

    public function getRequesterId(): string
    {
        return ApprovalRounds::participantId($this->approval->round($this->id)->requester);
    }

    public function getReviewerId(): ?string
    {
        $reviewer = $this->approval->round($this->id)->reviewer;

        return $reviewer === null ? null : ApprovalRounds::participantId($reviewer);
    }

    public function getExplanation(): ?string
    {
        return $this->approval->round($this->id)->explanation;
    }

    public function getDecidedAt(): ?CarbonImmutable
    {
        $decidedAt = $this->approval->round($this->id)->decided_at;

        return $decidedAt === null ? null : CarbonImmutable::parse($decidedAt);
    }

    public function approve(?string $explanation = null): void
    {
        $this->approval->decide($this->id, 'approved', $explanation);
    }

    public function reject(?string $explanation = null): void
    {
        $this->approval->decide($this->id, 'rejected', $explanation);
    }

    public function requestChanges(?string $explanation = null): void
    {
        $this->approval->decide($this->id, 'changesRequested', $explanation);
    }
}
