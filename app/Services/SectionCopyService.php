<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\GradingComponent;
use App\Models\Section;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Reuses a section's setup in other sections. It only ever adds to a target.
 */
class SectionCopyService
{
    /**
     * Sections the user may copy into: their own (any for an admin), with the
     * source's subject first.
     *
     * @return Collection<int, Section>
     */
    public function targets(User $user, Section $source): Collection
    {
        return Section::query()
            ->with(['subject', 'semester'])
            ->when(! $user->isAdmin(), fn ($query) => $query->where('faculty_id', $user->id))
            ->whereKeyNot($source->id)
            ->orderByDesc('semester_id')
            ->orderBy('name')
            ->get()
            ->sortByDesc(fn (Section $section) => $section->subject_id === $source->subject_id)
            ->values();
    }

    /**
     * The chosen targets. Any id outside targets() rejects the whole request.
     *
     * @param  array<int, string>  $encryptedIds
     * @return Collection<int, Section>
     */
    public function resolveTargets(User $user, Section $source, array $encryptedIds): Collection
    {
        $ids = collect($encryptedIds)->map(function (string $encryptedId): int {
            try {
                return (int) Crypt::decryptString($encryptedId);
            } catch (\Throwable) {
                abort(404);
            }
        })->unique();

        $sections = $this->targets($user, $source)->whereIn('id', $ids);

        abort_unless($sections->count() === $ids->count(), 403);

        return $sections->values();
    }

    /**
     * Add the components a target is missing (matched by name and period),
     * as long as that period stays within 100%.
     *
     * @param  Collection<int, GradingComponent>  $components
     * @return array{added: array<int, string>, existing: array<int, string>, over_limit: array<int, string>}
     */
    public function addMissingComponents(Collection $components, Section $target): array
    {
        return DB::transaction(function () use ($components, $target): array {
            // One copy at a time per section, so two clicks cannot add twice.
            Section::query()->whereKey($target->id)->lockForUpdate()->first();

            $result = ['added' => [], 'existing' => [], 'over_limit' => []];

            foreach ($components as $component) {
                $label = $component->period
                    ? "{$component->name} ({$component->period})"
                    : $component->name;

                if ($this->matchingComponent($component, $target)) {
                    $result['existing'][] = $label;

                    continue;
                }

                $used = (float) $target->gradingComponents()
                    ->where('period', $component->period)
                    ->sum('weight_percentage');

                if ($used + $component->weight_percentage > 100.01) {
                    $result['over_limit'][] = $label;

                    continue;
                }

                $target->gradingComponents()->create([
                    'name' => $component->name,
                    'weight_percentage' => $component->weight_percentage,
                    'max_score' => $component->max_score,
                    'period' => $component->period,
                    'order' => (int) $target->gradingComponents()->max('order') + 1,
                    'is_locked' => false,
                ]);

                $result['added'][] = $label;
            }

            return $result;
        });
    }

    /**
     * Copy an assignment and its questions into a section, as a draft. Student
     * work, lobbies and reports stay with the original.
     *
     * @param  array{due_date: ?string, answer_release_at: ?string, create_component: bool}  $options
     * @return array{status: 'copied'|'skipped', component: 'linked'|'added'|'missing'|'over_limit'|null}
     */
    public function copyAssignment(Assignment $assignment, Section $target, array $options): array
    {
        return DB::transaction(function () use ($assignment, $target, $options): array {
            Section::query()->whereKey($target->id)->lockForUpdate()->first();

            $duplicate = $target->assignments()
                ->where('title', $assignment->title)
                ->where('period', $assignment->period)
                ->exists();

            if ($duplicate) {
                return ['status' => 'skipped', 'component' => null];
            }

            [$componentId, $component] = $this->componentFor($assignment, $target, $options['create_component']);

            $copy = $assignment->replicate(['plagiarism_published_run_id']);
            $copy->fill([
                'section_id' => $target->id,
                'component_id' => $componentId,
                'module_id' => $this->moduleFor($assignment, $target),
                'is_published' => false,
                'due_date' => $options['due_date'],
                'answer_release_at' => $options['answer_release_at'],
            ])->save();

            foreach ($assignment->questions()->with('choices')->get() as $question) {
                $questionCopy = $question->replicate();
                $copy->questions()->save($questionCopy);

                foreach ($question->choices as $choice) {
                    $questionCopy->choices()->save($choice->replicate());
                }
            }

            $copy->syncGradingItem();

            return ['status' => 'copied', 'component' => $component];
        });
    }

    /**
     * The target's component for the copy, and how it was found.
     *
     * @return array{0: ?int, 1: 'linked'|'added'|'missing'|'over_limit'|null}
     */
    private function componentFor(Assignment $assignment, Section $target, bool $create): array
    {
        $component = $assignment->gradingComponent;

        if (! $component) {
            return [null, null];
        }

        if ($match = $this->matchingComponent($component, $target)) {
            return [$match->id, 'linked'];
        }

        if (! $create) {
            return [null, 'missing'];
        }

        $result = $this->addMissingComponents(collect([$component]), $target);

        return $result['added']
            ? [$this->matchingComponent($component, $target)->id, 'added']
            : [null, 'over_limit'];
    }

    private function moduleFor(Assignment $assignment, Section $target): ?int
    {
        $title = $assignment->module?->title;

        return $title === null
            ? null
            : $target->modules()->where('title', $title)->value('id');
    }

    public function matchingComponent(GradingComponent $component, Section $target): ?GradingComponent
    {
        $name = mb_strtolower(trim($component->name));

        return $target->gradingComponents()
            ->where('period', $component->period)
            ->get()
            ->first(fn (GradingComponent $other) => mb_strtolower(trim($other->name)) === $name);
    }
}
