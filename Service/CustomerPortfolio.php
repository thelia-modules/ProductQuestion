<?php

declare(strict_types=1);

/*
 * This file is part of the ProductQuestion module for Thelia 3.
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ProductQuestion\Service;

use Thelia\Domain\Sales\Service\PortfolioResolver;

/**
 * The customers the administrator of the request may see. Thelia 3.5 bounds a sales representative to
 * their portfolio; an older core has no portfolio: the resolver is then not injected and nothing is restricted.
 *
 * A question or an answer nobody owns (its account is gone) stays within everyone's reach.
 */
class CustomerPortfolio
{
    public function __construct(private readonly ?PortfolioResolver $resolver = null)
    {
    }

    public function reachesAuthor(?int $customerId): bool
    {
        return null === $customerId || null === $this->resolver || $this->resolver->reaches($customerId);
    }

    /**
     * The condition a query adds on its author column, null when nothing is restricted.
     */
    public function authorCondition(string $customerIdColumn): ?string
    {
        if (null === $this->resolver || !$this->resolver->isRestricted()) {
            return null;
        }

        return \sprintf('(%s IS NULL OR %s)', $customerIdColumn, $this->resolver->sqlCondition($customerIdColumn));
    }
}
