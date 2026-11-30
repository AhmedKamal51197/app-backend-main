<?php

namespace App\Services\Skill;

use App\Models\Skill;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Keywords typed by users (instead of picked from their category's list).
 *
 * - Same text as an existing keyword of the category (Arabic or English,
 *   ignoring case and extra spaces): the existing one is reused.
 * - Otherwise a new keyword is created as `pending`: it shows on the user's
 *   own service right away, and joins the category's list only after an
 *   admin approves it from the dashboard.
 */
class SkillSuggestionService
{
    /** Pending keywords one user may have waiting at the same time. */
    public const MAX_PENDING_PER_USER = 20;

    /**
     * @param int $categoryId
     * @param array<int, string> $names
     * @param User $user
     *
     * @return Collection<int, Skill>
     *
     * @throws ValidationException
     */
    public function resolve(int $categoryId, array $names, User $user): Collection
    {
        $names = collect($names)
            ->map(fn ($name) => self::normalize((string) $name))
            ->filter()
            ->unique(fn ($name) => mb_strtolower($name))
            ->values();

        $skills = collect();

        foreach ($names as $name) {
            $existing = Skill::query()
                ->where('category_id', $categoryId)
                ->where(function ($query) use ($name) {
                    $lower = mb_strtolower($name);
                    $query->whereRaw('LOWER(title_ar) = ?', [$lower])
                        ->orWhereRaw('LOWER(title_en) = ?', [$lower]);
                })
                ->orderByRaw("status = ? desc", [Skill::STATUS_APPROVED])
                ->first();

            if ($existing) {
                $skills->push($existing);
                continue;
            }

            $this->ensureUnderLimit($user);

            $skills->push(Skill::create([
                'title_ar' => $name,
                'title_en' => $name,
                'category_id' => $categoryId,
                'status' => Skill::STATUS_PENDING,
                'suggested_by' => $user->getAttribute('id'),
            ]));
        }

        return $skills;
    }

    /**
     * Trim and collapse inner spaces: "  web   design " -> "web design".
     */
    public static function normalize(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    }

    /**
     * @throws ValidationException
     */
    private function ensureUnderLimit(User $user): void
    {
        $pending = Skill::pending()->where('suggested_by', $user->getAttribute('id'))->count();

        if ($pending + 1 > self::MAX_PENDING_PER_USER) {
            throw ValidationException::withMessages([
                'new_skills' => __('You have too many keywords waiting for review, please wait until they are reviewed'),
            ]);
        }
    }

    /**
     * Keywords waiting for review, newest first (dashboard list).
     */
    public function pending(int $perPage): \Illuminate\Pagination\LengthAwarePaginator
    {
        return Skill::pending()
            ->with(['category', 'suggestedBy'])
            ->withCount('serviceTags')
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Approve: the keyword joins its category's list. The admin may fix the
     * text or add the translation at the same time.
     */
    public function approve(Skill $skill, array $data): Skill
    {
        $skill->update([
            'title_ar' => $data['title_ar'] ?? $skill->title_ar,
            'title_en' => $data['title_en'] ?? $skill->title_en,
            'status' => Skill::STATUS_APPROVED,
            'reviewed_at' => now(),
        ]);

        return $skill->fresh(['category', 'suggestedBy']);
    }

    /**
     * Reject: removed from every service, portfolio, profile and job using it.
     */
    public function reject(Skill $skill): void
    {
        DB::transaction(function () use ($skill) {
            foreach (['service_tags', 'portfolio_skills', 'skill_user', 'job_tags'] as $table) {
                DB::table($table)->where('skill_id', $skill->getAttribute('id'))->delete();
            }

            $skill->update(['reviewed_at' => now()]);
            $skill->delete();
        });
    }
}
