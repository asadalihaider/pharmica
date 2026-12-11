<?php

namespace App\Modules\Devices\Exceptions;

use RuntimeException;

/** The enrolment-code command refused: not a manager or owner of the tenant, or an unknown branch or device (Q-052). */
final class EnrolmentRefused extends RuntimeException {}
