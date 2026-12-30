<?php

namespace Filament\Actions\Imports;

use Filament\Context;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\ComponentOrigin;

/** @internal The page action owns the upload, rather than a field local to a modal. */
class ImportFile extends FileUpload
{
    public function __construct(
        private readonly Context $owner,
        private readonly string $exampleCsv,
    ) {
        parent::__construct('file');
        $this->upload($owner->getResolvedComponent()?->component->getUpload());
    }

    public function getSubmissionRules(Context $context, mixed $wireValue): array
    {
        return parent::getSubmissionRules($this->owner, $wireValue);
    }

    public function getProps(Context $context): array
    {
        return [
            ...parent::getProps($context),
            'uploadTarget' => ComponentOrigin::key($this->owner) ?? abort(404),
            'exampleCsv' => $this->exampleCsv,
        ];
    }
}
