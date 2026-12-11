<?php

namespace App\Modules\Devices\Exceptions;

use RuntimeException;

/** The enrolment code is unknown, already used or expired (sync-api.yaml registerDevice 422; Q-024). */
final class EnrolmentCodeInvalid extends RuntimeException {}
