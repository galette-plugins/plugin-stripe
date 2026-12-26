<?php

/**
 * This file is part of Galette Stripe plugin (https://galette-plugins.github.io/plugin-stripe).
 * SPDX-FileCopyrightText: Copyright © 2021-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Routes
 *
 * Routes are declared with attributes on controllers; this file loads the
 * plugin dependencies.
 */

//Include specific classes (stripe/stripe-php)
require_once __DIR__ . '/vendor/autoload.php';
