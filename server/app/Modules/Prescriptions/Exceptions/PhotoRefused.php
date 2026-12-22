<?php

namespace App\Modules\Prescriptions\Exceptions;

use RuntimeException;

/** A prescription photo that was not added; the message is for the user (Q-236). */
final class PhotoRefused extends RuntimeException {}
