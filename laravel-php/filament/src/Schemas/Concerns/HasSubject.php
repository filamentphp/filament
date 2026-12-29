<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Subject;

trait HasSubject
{
    protected ?Subject $subjectBinding = null;

    /** @internal */
    public function hasSubjectBinding(): bool
    {
        return $this->subjectBinding !== null;
    }

    /** @param class-string | object | array<array-key, mixed> | Closure(mixed ...): (class-string | object | array<array-key, mixed>) | null $subject */
    public function subject(string | object | array | null $subject): static
    {
        $this->subjectBinding = Subject::make($subject);

        return $this;
    }
}
