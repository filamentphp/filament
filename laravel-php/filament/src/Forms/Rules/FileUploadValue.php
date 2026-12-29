<?php

namespace Filament\Forms\Rules;

use Closure;
use Filament\Context;
use Filament\Forms\Components\FileUpload;
use Filament\Localization;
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
        $invalid = $messages['file'] ?? Localization::get('filament-forms::validation.file_upload.invalid');

        if ($this->field->isMultiple($this->context)) {
            if ($this->isObject || ! is_array($value) || ! array_is_list($value)) {
                $fail($invalid);

                return;
            }

            $files = $value;
        } else {
            $files = $value === null ? [] : [$value];
        }

        if (count($files) < $this->field->getMinFiles($this->context)) {
            $fail(str_replace(':min', (string) $this->field->getMinFiles($this->context), $messages['min'] ?? Localization::get('filament-forms::validation.file_upload.min')));

            return;
        }

        if (count($files) > $this->field->getMaxFiles($this->context)) {
            $fail(str_replace(':max', (string) $this->field->getMaxFiles($this->context), $messages['max'] ?? Localization::get('filament-forms::validation.file_upload.max')));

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
        $check = $this->field->getImageCheck($this->context);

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
                $fail($messages['dimensions'] ?? Localization::get('filament-forms::validation.file_upload.dimensions'));

                return;
            }
        }
    }

    protected function validName(mixed $name): bool
    {
        return is_string($name) && strlen($name) <= 255 && preg_match('/\S/u', $name) === 1 && ! preg_match('~[\\\\/\x00-\x1f\x7f]~', $name);
    }
}
