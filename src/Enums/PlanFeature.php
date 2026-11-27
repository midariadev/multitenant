<?php

namespace Midariadev\Multitenant\Enums;

/**
 * The catalogue of what a plan can include. Each plan says, per feature,
 * whether it is included (`plan_features`); the catalogue itself is code
 * because a feature that does not exist in code cannot be sold.
 *
 * Only the AI features are enforced today (`Midariadev\Multitenant\Support\Ai\AiAccess`). The
 * others are recorded so a plan can already say what it includes, and are
 * enforced when each gains a gate of its own.
 */
enum PlanFeature: string
{
    case Works = 'works';
    case Playbooks = 'playbooks';
    case TaxCalendar = 'tax_calendar';
    case Automations = 'automations';
    case Raci = 'raci';
    case ClientPortal = 'client_portal';
    case AdvancedReports = 'advanced_reports';
    case AiTaskAssistant = 'ai_task_assistant';
    case AiWorkIntelligence = 'ai_work_intelligence';
    case AiClientInformationReview = 'ai_client_information_review';
    case AiPlaybookGenerator = 'ai_playbook_generator';
    case AiCopilot = 'ai_copilot';
}
