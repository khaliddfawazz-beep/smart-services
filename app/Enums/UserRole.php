<?php

namespace App\Enums;

enum UserRole: string
{
    case STUDENT = 'student';
    case DEPARTMENT_HEAD = 'department_head';
}
