<?php

return [
    'parent_cycle' => 'A department cannot be placed under itself or one of its own sub-departments.',
    'parent_inactive' => 'The parent department must exist and be active.',
    'self_manager' => 'You cannot make yourself the manager of a department, directly or by moving a department under one you manage. Ask another administrator.',
    'self_manager_employee' => 'You cannot move an employee into a department you head. Ask another administrator.',
    'manager_inactive' => 'The department manager must be an active employee.',
    'has_active_employees' => 'Move its :count active employee(s) to another department first.',
    'has_active_children' => 'Move or deactivate its active sub-departments first: :departments.',
    'job_title_in_use' => 'This job title is used by employees and cannot be deleted. Deactivate it instead.',
];
