<?php

/*
| Links: quick links to often used web pages, for every ERP user.
| Company links are managed by the admin (for everyone, chosen roles and / or departments);
| every user can add own links that nobody else sees.
*/

return [
    'code' => 'links',
    'name' => 'Links',
    'icon' => 'bookmark',
    'sort' => 5,
    'version' => '1.0.0',

    'permissions' => [
        'links.company.manage' => ['Links: manage company links (for everyone, roles, departments)'],
    ],

    'navigation' => [
        ['title' => 'Links', 'href' => '/links', 'icon' => 'Bookmark', 'permission' => null, 'group' => 'Modules'],
    ],

    'roles' => [],

    'settings' => [],
];
