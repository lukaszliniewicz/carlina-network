<?php

/**
 * Names that other plugins and themes call. They are the Network's public names, with the
 * IARF_NETWORK_API they are stable under. tests/extension_contract_test.php proves that each one exists,
 * and ops/build-extending-doc.php lists them in docs/EXTENDING.md.
 *
 * kind: class, function, action or filter. For an action the name is the value of the hook; the
 * constant, when it names the hook, is given as `constant`.
 *
 * @return array<int,array{name:string,kind:string,summary:string,constant?:string}>
 */
return [
    [ 'name' => 'IARF_Media_Registry', 'kind' => 'class', 'summary' => 'Looks up protected media.' ],
    [ 'name' => 'IARF_Protected_Media_Ingest_Service', 'kind' => 'class', 'summary' => 'Stores uploaded pictures in protected storage.' ],
    [ 'name' => 'IARF_GDrive_Service', 'kind' => 'class', 'summary' => 'Google Drive access for documents and files.' ],
    [ 'name' => 'IARF_LMS_Localization_Service', 'kind' => 'class', 'summary' => 'Interface languages of course pages.' ],
    [ 'name' => 'IARF_Cal_Worship_Query', 'kind' => 'class', 'summary' => 'Reads the worship catalogue for the calendar.' ],
    [ 'name' => 'IARF_Cal_Worship_Embed', 'kind' => 'class', 'summary' => 'Embeds worship entries in event pages.' ],
    [ 'name' => 'iarf_get_email_template', 'kind' => 'function', 'summary' => 'Returns an e-mail template by name.' ],
    [ 'name' => 'iarf_security_audit_event', 'kind' => 'function', 'summary' => 'Writes an event to the security audit log.' ],
    [ 'name' => 'iarf_verify_service_request', 'kind' => 'function', 'summary' => 'Checks a signed request from a companion service.' ],
    [ 'name' => 'iarf_get_config_secret', 'kind' => 'function', 'summary' => 'Reads a configured secret for a companion service.' ],
    [ 'name' => 'iarf_rate_limit_identity', 'kind' => 'function', 'summary' => 'Counts requests per identity in a time window.' ],
    [ 'name' => 'iarf_group_contacts_register_providers', 'kind' => 'action', 'summary' => 'Lets a plugin register a group contacts provider.', 'constant' => 'IARF_Group_Contacts_Providers::REGISTER_ACTION' ],
    [ 'name' => 'iarf_new_activity', 'kind' => 'action', 'summary' => 'A new activity post was published.' ],
    [ 'name' => 'iarf_group_meeting_changed', 'kind' => 'action', 'summary' => 'A group meeting was created or changed.' ],
    [ 'name' => 'iarf_calendar_event_changed', 'kind' => 'action', 'summary' => 'A calendar event was created or changed.' ],
    [ 'name' => 'iarf_lms_user_enrolled', 'kind' => 'action', 'summary' => 'A member enrolled in a course.' ],
    [ 'name' => 'iarf_lms_completion_achieved', 'kind' => 'action', 'summary' => 'A member completed a course.' ],
    [ 'name' => 'iarf_digest_sent', 'kind' => 'action', 'summary' => 'A digest e-mail was sent.' ],
];
