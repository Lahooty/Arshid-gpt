<?php

namespace Modules\\Identity\\Domain\\Authorization;

enum PermissionDecision: string
{
    case ALLOW = 'allow';
    case DENY = 'deny';
}
