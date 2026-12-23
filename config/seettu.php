<?php

return [
    // Penalty percentage (an agreement's penalty_rules.amount overrides this)
    'penalty_percent' => 5,

    // pct_unpaid | pct_total | flat_one_month
    'default_policy' => 'pct_unpaid',

    // Late fee: percentage of the period amount, charged after the grace period
    'late_fee_percent' => 2,
    'grace_days' => 5,
    'weekly_grace_days' => 2,
    'daily_grace_days' => 1,

    // true  = a walk-out member gets back paid money minus the penalty at term end
    // false = the group keeps everything they paid
    'walkout_refund' => true,
];