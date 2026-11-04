<?php

namespace App\Enums;

enum PluginConfigVisibility: string
{
    case Public = 'public';
    case Private = 'private';
    case Secret = 'secret';
}
