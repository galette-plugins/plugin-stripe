<?php

/**
 * This file is part of Galette Stripe plugin (https://galette-plugins.github.io/plugin-stripe).
 * SPDX-FileCopyrightText: Copyright © 2021-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteStripe;

use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Plugins\ContentSecurityPolicyProviderInterface;
use Galette\Core\Plugins\DashboardProviderInterface;
use Galette\Core\Plugins\MenuProviderInterface;
use Galette\Core\Plugins\PublicPagesProviderInterface;
use Galette\Core\Preferences;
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
    ContentSecurityPolicyProviderInterface
{
    #[Inject]
    private readonly Db $zdb; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly Login $login; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly Preferences $preferences; //@phpstan-ignore-line injected from DI

    /**
     * Get plugins menus
     *
     * @return array<string, string|array<string,mixed>>
     */
    public function getMenus(): array
    {
        $content = [
            'title' => _T("Stripe", "stripe"),
            'icon' => 'stripe'
        ];
        $content['items'] = [];

        if ($this->login->isAdmin() || $this->login->isStaff()) {
            $content['items'] = [
                [
                    'label' => _T("Stripe History", "stripe"),
                    'route' => [
                        'name' => 'stripe_history'
                    ]
                ],
                [
                    'label' => _T("Settings"),
                    'route' => [
                        'name' => 'stripe_preferences'
                    ]
                ]
            ];
        }

        $menus['plugin_stripe'] = $content;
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
     * amounts moved to core contributions types.
     */
    public function getLegacyDbVersion(): ?float
    {
        return $this->zdb->tableExists(STRIPE_PREFIX . 'types_cotisation_prices') ? 0.0 : null;
    }
}
