<?php

namespace HuseyinFiliz\Rewind\Api;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use HuseyinFiliz\Rewind\RewindYear;

class ForumResourceFields
{
    public function __construct(private RewindYear $years)
    {
    }

    /** @return list<Schema\Boolean|Schema\Integer> */
    public function __invoke(): array
    {
        return [
            Schema\Boolean::make('canViewRewind')
                ->get(fn ($model, Context $context) => $context->getActor()->hasPermission('huseyinfiliz-rewind.viewForum')),
            Schema\Boolean::make('canGenerateRewind')
                ->get(fn ($model, Context $context) => $context->getActor()->hasPermission('huseyinfiliz-rewind.generate')),
            Schema\Boolean::make('canModerateRewind')
                ->get(fn ($model, Context $context) => $context->getActor()->hasPermission('huseyinfiliz-rewind.moderate')),
            Schema\Integer::make('rewindPreviousYear')
                ->get(fn () => $this->years->previous()),
        ];
    }
}
