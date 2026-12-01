<?php

namespace Aldanux\StatamicPolls\Enums;

/**
 * What a closed poll shows. Results is the ranking with counts; Winner hides every count and
 * shows only the winner (an image uploaded by the editors, or the winning answer itself), for
 * polls where publishing how many votes each nominee got would embarrass the runners-up.
 */
enum ClosedDisplay: string
{
    case Results = 'results';
    case Winner = 'winner';
}
