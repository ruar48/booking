<?php

namespace App\Enums;

/**
 * How far along staff are in running a paddle-stacking session.
 */
enum OpenPlayBoardStatus: string
{
    /** Players may stack, but nobody is called and the board isn't public. */
    case NotStarted = 'not_started';

    /** Groups are called and the board is public. */
    case Live = 'live';

    /** Games on court finish, but no more are called. */
    case LastGames = 'last_games';

    /** Over: only the results are shown. */
    case Ended = 'ended';
}
