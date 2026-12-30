<?php

return [
    /*
    | Home lists (freelancers, freelancers' works): only identity-verified (KYC approved)
    | freelancers when true. When false everyone is listed, verified freelancers first,
    | and cards keep the "verified" badge (kyc_verified).
    */
    'home_requires_kyc' => (bool) env('MOAWEN_HOME_REQUIRES_KYC', false),

    /*
    | Freelancers' works: when true, a new or edited work waits for the admin's approval.
    | Turn it on once the dashboard can approve and reject works; until then they are
    | published at once. The works that are already visible stay visible.
    */
    'review_portfolios' => (bool) env('MOAWEN_REVIEW_PORTFOLIOS', false),
];
