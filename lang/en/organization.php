<?php

return [
    'parent_cycle' => 'A department cannot be placed under itself or one of its own sub-departments.',
    'parent_inactive' => 'The parent department must exist and be active.',
    'manager_inactive' => 'The department manager must be an active employee.',
    'has_active_employees' => 'Move its :count active employee(s) to another department first.',
    'has_active_children' => 'Move or deactivate its active sub-departments first: :departments.',
    'job_title_in_use' => 'This job title is used by employees and cannot be deleted. Deactivate it instead.',
];
