<?php

namespace Midariadev\Multitenant\Enums;

/**
 * The quality of model a plan grants. A plan names a tier, never a model:
 * `ai.model_policy.tiers` is where a tier becomes a provider and a model, so
 * models can change without touching a plan.
 */
enum AiModelTier: string
{
    case Standard = 'standard';
    case Advanced = 'advanced';
}
