<?php

/*
 * Contract imported from MODOS_OPERACAO.md
 * - Invoice reads must be filtered through InvoiceService::securityFilter().
 * - The ApiPlatform extension keeps collection and item scoping aligned with the invoice domain service.
 */

namespace ControleOnline\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ControleOnline\Entity\Invoice;
use ControleOnline\Library\CashEffect;
use ControleOnline\Service\InvoiceService;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\RequestStack;

class InvoiceSecurityExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        $this->applySecurityFilter($queryBuilder, $resourceClass);
        $this->excludeNonCashEntries($queryBuilder, $resourceClass);
    }

    public function applyToItem(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        array $identifiers,
        ?Operation $operation = null,
        array $context = []
    ): void {
        $this->applySecurityFilter($queryBuilder, $resourceClass);
    }

    private function applySecurityFilter(QueryBuilder $queryBuilder, string $resourceClass): void
    {
        if ($resourceClass !== Invoice::class) {
            return;
        }

        $this->invoiceService->securityFilter(
            $queryBuilder,
            $resourceClass,
            'api_platform',
            $queryBuilder->getRootAliases()[0] ?? null
        );
    }

    /**
     * Competence entries (meta.cash_effect = false, api-platform-integration#407) are not accounts to pay or
     * receive: lists and totals ignore them. They stay reachable by id, by order (orderId) or on request
     * (includeNonCash=1), so the order financial detail can still show them.
     */
    private function excludeNonCashEntries(QueryBuilder $queryBuilder, string $resourceClass): void
    {
        if ($resourceClass !== Invoice::class || !isset($queryBuilder->getRootAliases()[0])) {
            return;
        }

        $query = $this->requestStack?->getCurrentRequest()?->query;
        if ($query !== null && ($query->get('orderId') || in_array($query->get('includeNonCash'), ['1', 1, true, 'true'], true))) {
            return;
        }

        $queryBuilder->andWhere(CashEffect::dql($queryBuilder->getRootAliases()[0]));
    }
}
