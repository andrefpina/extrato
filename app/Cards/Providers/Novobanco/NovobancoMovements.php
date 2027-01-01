<?php

namespace App\Cards\Providers\Novobanco;

use Carbon\CarbonImmutable;

/**
 * The card movements Novobanco listed, and whether the listing stopped
 * because its next page needs a second approval in the app.
 */
final readonly class NovobancoMovements
{
    /**
     * @param  list<array<mixed>>  $rows  in Novobanco's order, grouped by statement and not sorted by date
     * @param  bool  $stoppedForApproval  whether a next page was left unread because it needs a second approval in the app
     * @param  CarbonImmutable|null  $lastPageNewestDay  the newest day among the rows of the last page read that had any; when the
     *                                                   listing stopped, the unread pages can hold rows up to this day, newer
     *                                                   than the oldest row read
     */
    public function __construct(
        public array $rows,
        public bool $stoppedForApproval,
        public ?CarbonImmutable $lastPageNewestDay = null,
    ) {}
}
