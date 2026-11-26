<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Automatic Posting Approval
    |--------------------------------------------------------------------------
    |
    | A client's posting is approved the moment it is published: it opens
    | straight away and reaches the student board under the usual visibility
    | rules, without waiting in the admin queue. Administrators still see every
    | posting on the dashboard, can read it in full, and remove one that is
    | reported or breaks the platform rules.
    |
    | Set this to false to send postings through "pending review" again, where
    | only an administrator's Approve opens them.
    |
    */

    'auto_approve' => (bool) env('PROJECTS_AUTO_APPROVE', true),

];
