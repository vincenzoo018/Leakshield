<?php

/*
|--------------------------------------------------------------------------
| Document editing permissions
|--------------------------------------------------------------------------
|
| Who may edit a document's details (metadata) or upload a new version of its file. App\Policies\DocumentPolicy
| checks these on every request, so hiding a button is never the only protection. On top of the role, a person
| may only edit details while the document is with them, or as its filer until the first recipient receives it;
| Admin edits details without holding the document. A new version is uploaded only by the document's uploader:
| before the first recipient receives it, or once it is returned to them (every return goes back to the uploader).
| CART only monitors and never changes documents.
|
*/

return [
    'roles' => [
        'Receiving Clerk' => ['documents.edit_metadata', 'documents.create_revision'],
        'Department Head' => ['documents.edit_metadata', 'documents.create_revision'],
        'HR'              => ['documents.edit_metadata', 'documents.create_revision'],
        'Mayor'           => ['documents.create_revision'],
        'Admin'           => ['documents.edit_metadata'],
        'CART'            => [],
        // LeakShield roles (config/leakshield.php) never handle documents
        'Data Protection Officer' => [],
        'Security Analyst'        => [],
    ],

    // Roles that may upload a new version only of a document returned to them (the client brought a corrected file)
    'revision_only_when_returned' => ['Receiving Clerk'],

    // Every other role handles documents and must have a document PIN (asked before downloads and exports)
    'pin_exempt_roles' => ['CART', 'Data Protection Officer', 'Security Analyst'],
];
