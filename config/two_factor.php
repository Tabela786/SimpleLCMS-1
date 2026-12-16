<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Two-step login
    |--------------------------------------------------------------------------
    |
    | When this is "required" (the default), every user must set up an
    | authenticator app before they can use the rest of the system. That
    | applies from the first sign-in after the update. There is no grace
    | period unless this value is changed.
    |
    | A grace period, or turning the requirement off, needs no code change.
    | Set the value to one of:
    |
    |   required            Compulsory from the first sign-in (default).
    |   optional            Users may skip setup (the previous behaviour).
    |   a date YYYY-MM-DD   Optional until that date, then required.
    |                        Example: 2027-01-31
    |
    | Anything else is treated as "required", so a typo cannot switch the
    | protection off. Switching two-step login off stays blocked either way.
    |
    */

    'enforcement' => env('TWO_FACTOR_ENFORCEMENT', 'required'),

];
