<?php

namespace HuseyinFiliz\Rewind\Job;

use Flarum\Queue\AbstractJob;
use HuseyinFiliz\Rewind\CommunitySnapshotGenerator;

class GenerateCommunitySnapshot extends AbstractJob
{
    public function __construct(public int $year)
    {
        parent::__construct();
    }

    public function handle(CommunitySnapshotGenerator $generator): void
    {
        $generator->generate($this->year, true);
    }
}
