<?php

/**
 * This file is part of Galette Stripe plugin (https://galette-plugins.github.io/plugin-stripe).
 * SPDX-FileCopyrightText: Copyright © 2021-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Plugins\PluginDefinition;

return new PluginDefinition(
    name: 'Galette Stripe',                                      //Name
    desc: 'Stripe integration',                                  //Short description
    author: 'Mathieu PELLEGRIN, Manuel HER, Guillaume AGNIERAY', //Author
    version: '1.0.0',                                            //Version
    compver: '2.0.0',                                            //Galette compatible version
    route: 'stripe',                                             //Routing name and translation domain
    date: '2026-10-08',                                          //Release date
    acls: [                                                      //Permissions needed
        //exact names: Galette catches every route containing "preferences" or "history" in a regular expression
        'stripe_preferences'        => 'stripe:configure',
        'store_stripe_preferences'  => 'stripe:configure',
        'stripe_history'            => 'stripe:history',
        'filter_stripe_history'     => 'stripe:history',
        'refresh_currencies'        => 'stripe:keys'
    ],
    dbver: 1.10                                                  //DB version
);
