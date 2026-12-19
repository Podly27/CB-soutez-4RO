<?php

namespace App\Exceptions;

// Google recognized the token for this site and action, but the score was too low.
final class RecaptchaScoreRejected extends ForbiddenException
{
}
