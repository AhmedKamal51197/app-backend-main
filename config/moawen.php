<?php

return [
    /*
    | Home lists (freelancers, freelancers' works): only identity-verified (KYC approved)
    | freelancers when true. When false everyone is listed, verified freelancers first,
    | and cards keep the "verified" badge (kyc_verified).
    */
    'home_requires_kyc' => (bool) env('MOAWEN_HOME_REQUIRES_KYC', false),
];
