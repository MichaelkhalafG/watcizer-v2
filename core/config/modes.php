<?php

/*
| THE MODES (2026-12-04, App\Domain\Modes\Modes): Testing, Emergency, Lock.
|
| Their state is ONE small JSON file, read on the requests that need it: no database query, no cache entry (a deploy's
| cache:clear must not switch a mode off). Empty = storage/app/modes/state.json. The tests point it at a file of their own.
*/
return [
    'file' => (string) env('MODES_FILE', ''),
];
