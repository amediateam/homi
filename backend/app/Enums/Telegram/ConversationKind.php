<?php

namespace App\Enums\Telegram;

/**
 * The kinds of the bot's one conversation per user (WP-51): the radar wizard (WP-54), its edit mode (WP-55), the owner
 * check of `/owner` (WP-56), the cabinet phone prompt (WP-88) and the confirmation of `/privacy` deletion (WP-56).
 * Starting any of them replaces the current one.
 */
enum ConversationKind: string
{
    case WizardNew = 'wizard_new';
    case WizardEdit = 'wizard_edit';
    case Owner = 'owner';
    case OwnerPhone = 'owner_phone';
    case PrivacyDelete = 'privacy_delete';
}
