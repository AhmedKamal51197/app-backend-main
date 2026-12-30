<?php

namespace App\Traits;

/**
 * Services and works hidden by their owner (who can show them again) or by the admin (with a reason).
 */
trait HidesContent
{
    // getAttribute('hidden'): inside a model, $this->hidden is Eloquent's own list of hidden attributes

    /** @param string $by admin | provider */
    public function toggleHiddenBy(string $by, ?string $reason = null): static
    {
        if ($by === 'provider' && $this->getAttribute('hidden') && $this->hidden_by === 'admin') {
            throw new \Exception(__('Hidden by the admin, you cannot show it again'));
        }

        $hide = !$this->getAttribute('hidden');
        $this->update([
            'hidden' => $hide,
            'hidden_by' => $hide ? $by : null,
            'hidden_reason' => $hide && $by === 'admin' ? (trim((string) $reason) ?: null) : null,
        ]);

        return $this;
    }

    /** new = never approved, update = edited after an approval, null = nothing to review. */
    public function reviewType(): ?string
    {
        if ($this->is_approved || $this->rejected_at) {
            return null;
        }

        return $this->first_approved_at ? 'update' : 'new';
    }

    /** Fields for the owner and the dashboard. */
    public function visibilityInfo(): array
    {
        return [
            'hidden_by' => $this->getAttribute('hidden') ? $this->hidden_by : null,
            'hidden_reason' => $this->getAttribute('hidden') ? $this->hidden_reason : null,
            'review_type' => $this->reviewType(),
        ];
    }
}
