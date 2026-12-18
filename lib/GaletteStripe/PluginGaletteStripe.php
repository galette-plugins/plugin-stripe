<?php

/**
 * This file is part of Galette Stripe plugin (https://galette-plugins.github.io/plugin-stripe).
 * SPDX-FileCopyrightText: Copyright © 2021-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteStripe;

use DI\Attribute\Inject;
use Galette\Access\AccessControl;
use Galette\Access\Permission;
use Galette\Core\Authentication;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Plugins\ContentSecurityPolicyProviderInterface;
use Galette\Core\Plugins\DashboardProviderInterface;
use Galette\Core\Plugins\MenuProviderInterface;
use Galette\Core\Plugins\PermissionsProviderInterface;
use Galette\Core\Plugins\PreferencesProviderInterface;
use Galette\Core\Plugins\PublicPagesProviderInterface;
use Galette\Core\Preferences;
use Galette\Core\PreferencesSchema;
use Galette\Core\GalettePlugin;
use Galette\Enums\PublicPageVisibility;

/**
 * Plugin Galette Legal Notices
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 * @author Mathieu PELLEGRIN <dev@pingveno.net>
 * @author manuelh78 <manuelh78dev@ik.me>
 * @author Guillaume AGNIERAY <dev@agnieray.net>
 */

class PluginGaletteStripe extends GalettePlugin implements
    MenuProviderInterface,
    DashboardProviderInterface,
    PublicPagesProviderInterface,
    ContentSecurityPolicyProviderInterface,
    PermissionsProviderInterface,
    PreferencesProviderInterface
{
    #[Inject]
    private readonly Db $zdb; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly Login $login; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly Preferences $preferences; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly AccessControl $accessControl; //@phpstan-ignore-line injected from DI

    /**
     * Get the permissions the plugin declares
     *
     * @return array<Permission>
     */
    public function getPermissions(): array
    {
        return [
            new Permission(
                name: 'stripe:history',
                label: _T('See Stripe payments history', 'stripe'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'stripe:configure',
                label: _T('Choose Stripe payment reasons', 'stripe'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'stripe:keys',
                label: _T('Change Stripe keys, country and currency', 'stripe'),
                level: Authentication::ACCESS_ADMIN,
                group: false
            ),
        ];
    }

    /**
     * Get the preferences the plugin declares
     *
     * Only secrets: Galette stores sensitive preferences encrypted.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getPreferences(): array
    {
        $secret = [
            'type' => PreferencesSchema::TYPE_STRING,
            'default' => '',
            'sensitive' => true
        ];

        return [
            Stripe::PREF_PRIVKEY => $secret,
            Stripe::PREF_WEBHOOK_SECRET => $secret
        ];
    }

    /**
     * Get plugins menus
     *
     * @return array<string, string|array<string,mixed>>
     */
    public function getMenus(): array
    {
        $menus = [];

        if ($this->accessControl->can('stripe:history')) {
            $menus['plugin_stripe'] = [
                'title' => _T("Stripe", "stripe"),
                'icon' => 'stripe',
                'items' => [
                    [
                        'label' => _T("Stripe History", "stripe"),
                        'route' => [
                            'name' => 'stripe_history'
                        ]
                    ]
                ]
            ];
        }

        //settings go to the configuration menu, among other plugins ones
        if ($this->accessControl->can('stripe:configure')) {
            $menus['configuration'] = [
                'title' => _T("Stripe", "stripe"),
                'items' => [
                    [
                        'label' => _T("Stripe", "stripe"),
                        'title' => _T("Stripe Settings", "stripe"),
                        'route' => [
                            'name' => 'stripe_preferences'
                        ]
                    ]
                ]
            ];
        }

        return $menus;
    }

    /**
     * Get plugins public menus
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getPublicMenus(): array
    {
        return [
            [
                'label' => _T("Stripe payment form", "stripe"),
                'route' => [
                    'name' => 'stripe_form'
                ],
                'icon' => 'credit card outline'
            ]
        ];
    }

    /**
     * Get the public pages the plugin declares
     *
     * @return array<string, array{routes: list<string>, default?: int}>
     */
    public function getPublicPages(): array
    {
        return [
            'form' => [
                'routes' => ['stripe_form', 'stripe_formCheckout'],
                //late members and donors must be able to pay
                'default' => PublicPageVisibility::Everyone->value
            ],
        ];
    }

    /**
     * Get the label of a declared public page
     *
     * @param string $id Page identifier
     */
    public function getPublicPageLabel(string $id): string
    {
        return _T("Stripe payment form", "stripe");
    }

    /**
     * Get plugins dashboards
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getDashboards(): array
    {
        $contents = [];

        if ($this->preferences->showPublicPage($this->login, 'pref_stripe_publicpages_visibility_form')) {
            $contents[] = [
                'label' => _T("Stripe payment form", "stripe"),
                'route' => [
                    'name' => 'stripe_form'
                ],
                'icon' => 'credit_card'
            ];
        }
        return $contents;
    }

    /**
     * Get current logged-in user plugins dashboards
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getMyDashboards(): array
    {
        return [];
    }

    /**
     * Get the external sources the plugin pages need
     *
     * The payment form posts to Galette, which redirects to Stripe Checkout:
     * browsers apply form-action to that redirection.
     *
     * @return array<string, list<string>>
     */
    public function getCspSources(): array
    {
        return [
            'form-action' => ['https://checkout.stripe.com'],
        ];
    }

    /**
     * Is the plugin fully installed (including database, extra configuration, etc.)?
     */
    public function isInstalled(): bool
    {
        return
            $this->zdb->tableExists(STRIPE_PREFIX . Stripe::TABLE)
            && $this->zdb->TableExists(STRIPE_PREFIX . StripeHistory::TABLE)
        ;
    }

    /**
     * Database version of tables installed before versions tracking
     *
     * 0.0.x releases had their own prices table, dropped in 1.0.0 when
     * amounts moved to core contributions types. 1.0.0 kept secrets in clear
     * among the settings of the plugin.
     */
    public function getLegacyDbVersion(): ?float
    {
        if ($this->zdb->tableExists(STRIPE_PREFIX . 'types_cotisation_prices')) {
            return 0.0;
        }

        $select = $this->zdb->select(STRIPE_PREFIX . Stripe::TABLE);
        $select->where(['nom_pref' => 'stripe_privkey']);
        return $this->zdb->execute($select)->count() > 0 ? 1.0 : null;
    }
}
