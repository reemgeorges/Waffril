<?php
return [
    'title' => 'Activity and distance', 'order_title' => 'Driver distance by order', 'period' => 'Period',
    'today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'custom' => 'Custom dates',
    'from' => 'From', 'to' => 'To', 'date' => 'Date', 'daily' => 'Daily breakdown',
    'total_m' => 'Total recorded distance', 'on_order_m' => 'During orders', 'idle_m' => 'Without orders',
    'transition_m' => 'During state changes', 'observed_hours' => 'Valid observation hours (not shift hours)',
    'completed' => 'Completed orders', 'segments' => 'Observed segments', 'gaps' => 'Baselines or observation gaps',
    'to_pickup_m' => 'To store', 'to_customer_m' => 'To customer', 'shared_m' => 'Distance shared with other orders',
    'quoted' => 'Pricing distance', 'no_data' => 'No valid measured distance for this period or order.',
    'notice' => 'GPS sample estimate since the new tracking started; gaps and location quality may reduce it. Segments use their end date. Not a final payroll measurement.',
    'shared_notice' => 'Shared segments appear on each order observed in the same phase, but count once in the driver total. Do not sum order rows to obtain the driver total.',
    'range_error' => 'Choose valid dates, up to 366 days and no later than today.',
    'truncated' => 'Showing the first 200 orders; narrow the date range for the rest.', 'offline' => 'Tracking is not allowed outside availability or an active delivery.',
];
