<?php

namespace App\Modules\Monitoring\Checks;

/** One of the REC-5 checks. */
interface Check
{
    /**
     * The failures found now, key => message. A key is the check's name, or the name and a subject
     * after a colon (for example `unsynced:4:12`), so each subject is alerted and cleared on its own.
     *
     * @return array<string, string>
     */
    public function failures(): array;
}
