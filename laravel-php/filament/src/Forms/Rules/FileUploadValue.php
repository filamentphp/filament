<?php

namespace Filament\Forms\Rules;

use Closure;
use Filament\Context;
use Filament\Forms\Components\FileUpload;
use Filament\Upload;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Exceptions\HttpResponseException;

class FileUploadValue implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(
        protected FileUpload $field,
        protected Context $context,
        protected Upload $upload,
        protected bool $isObject,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $messages = $this->field->getValidationMessages($this->context);
        $invalid = $messages['file'] ?? 'The selected :attribute is invalid.';

        if ($this->field->isMultiple()) {
            if ($this->isObject || ! is_array($value) || ! array_is_list($value)) {
                $fail($invalid);

                return;
            }

            $files = $value;
        } else {
            $files = $value === null ? [] : [$value];
        }

        if (count($files) < $this->field->getMinFiles()) {
            $fail(str_replace(':min', (string) $this->field->getMinFiles(), $messages['min_files'] ?? 'The :attribute field must have at least :min files.'));

            return;
        }

        if (count($files) > $this->field->getMaxFiles()) {
            $fail(str_replace(':max', (string) $this->field->getMaxFiles(), $messages['max_files'] ?? 'The :attribute field must not have more than :max files.'));

            return;
        }

        $references = [];

        foreach ($files as $file) {
            if ($this->field->hasFileNames()) {
                if (! is_array($file) || count($file) !== 2 || ! $this->validName($file['name'] ?? null)) {
                    $fail($invalid);

                    return;
                }

                $file = $file['reference'] ?? null;
            }

            if (! is_string($file) || preg_match('/\S/u', $file) !== 1 || isset($references[$file])) {
                $fail($invalid);

                return;
            }

            $references[$file] = $file;
        }

        // Check all shapes and counts before resolving any file. Don't generate links on submission.
        $image = $this->field->getImage();
        $check = $image === null ? null : static fn (string $path): bool => $image->acceptsDimensions(@getimagesize($path));

        foreach ($references as $reference) {
            try {
                $valid = $this->upload->validateFile($reference, $check);
            } catch (HttpResponseException $exception) {
                if (! in_array($exception->getResponse()->getStatusCode(), [403, 404, 422], true)) {
                    throw $exception;
                }

                $fail($invalid);

                return;
            }

            if (! $valid) {
                $fail($messages['dimensions'] ?? 'The :attribute field has invalid image dimensions.');

                return;
            }
        }
    }

    protected function validName(mixed $name): bool
    {
        return is_string($name) && strlen($name) <= 255 && preg_match('/\S/u', $name) === 1 && ! preg_match('~[\\\\/\x00-\x1f\x7f]~', $name);
    }
}
