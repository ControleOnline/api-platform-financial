<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Invoice;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderInvoice;
use ControleOnline\Entity\PaymentType;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Document;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface
as Security;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RequestStack;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Wallet;
use ControleOnline\Service\OrderService;
use ControleOnline\Service\OrderProductQueueService;
use DateTime;
use Exception;

use function PHPUnit\Framework\throwException;

class InvoiceService
{
    private $request;

    public function __construct(
        private EntityManagerInterface $manager,
        private Security $security,
        private PeopleService $peopleService,
        private RequestStack $requestStack,
        private BraspagService $braspagService,
        private StatusService $statusService,
        private OrderPrintService $orderPrintService,
        private OrderService $orderService,
        private OrderProductQueueService $orderProductQueueService,
        private mixed $periodicReceivableDispatcher = null,
        private ?MarkOverdueInvoicesService $markOverdueInvoicesService = null,
        private ?NotifyOverdueChargesService $notifyOverdueChargesService = null,
    ) {
        $this->request = $this->requestStack->getCurrentRequest();
    }

    /**
     * Delegate to MarkOverdueInvoicesService (api-community#63/#64 modularization).
     * @return array{updated: int, skipped: int, errors: int}
     */
    public function markOverdueInvoices(?\DateTimeInterface $asOf = null): array
    {
        if ($this->markOverdueInvoicesService === null) {
            throw new \RuntimeException('MarkOverdueInvoicesService is not configured');
        }
        return $this->markOverdueInvoicesService->markOverdueInvoices($asOf);
    }

    /**
     * Delegate to NotifyOverdueChargesService (api-community#64 modularization).
     * @return array{groups: int, email_ok: int, email_fail: int, whatsapp_ok: int, whatsapp_fail: int, invoices_marked: int, skipped: int}
     */
    public function notifyOverdueCharges(?\DateTimeInterface $asOf = null): array
    {
        if ($this->notifyOverdueChargesService === null) {
            throw new \RuntimeException('NotifyOverdueChargesService is not configured');
        }
        return $this->notifyOverdueChargesService->notifyOverdueCharges($asOf);
    }

    /**
     * Terminal / paid invoice realStatus values that must not regress to waiting payment.
     * Legitimate exits (cancel, chargeback, refund) use distinct realStatus values.
     */
    private const PAID_INVOICE_REAL_STATUSES = ['paid', 'closed'];

    private const WAITING_PAYMENT_LIKE_REAL_STATUSES = [
        'waiting payment',
        'waiting retrieve',
        'pending',
    ];

    public function setPayed(Invoice $invoice)
    {
        $status = $this->statusService->discoveryStatus(
            'closed',
            'paid',
            'invoice'
        );
        $this->applyInvoiceStatus($invoice, $status);
        $this->manager->persist($invoice);
        $this->manager->flush();
        return $invoice;
    }

    /**
     * Apply invoice status with guard against regressing a paid/closed invoice
     * back to waiting-payment-like states (stale callbacks, out-of-order events).
     *
     * Cancel / refund / chargeback transitions remain allowed because they use
     * distinct realStatus values outside WAITING_PAYMENT_LIKE_REAL_STATUSES.
     */
    public function applyInvoiceStatus(Invoice $invoice, Status $newStatus): void
    {
        $current = $invoice->getStatus();
        $currentReal = $this->normalizeStatusValue($current?->getRealStatus());
        $newReal = $this->normalizeStatusValue($newStatus->getRealStatus());

        if (
            $currentReal !== null
            && in_array($currentReal, self::PAID_INVOICE_REAL_STATUSES, true)
            && in_array($newReal, self::WAITING_PAYMENT_LIKE_REAL_STATUSES, true)
        ) {
            // Ignore obsolete update; keep terminal paid/closed state.
            return;
        }

        $invoice->setStatus($newStatus);
    }

    public function isInvoicePaidOrClosed(Invoice $invoice): bool
    {
        $real = $this->normalizeStatusValue($invoice->getStatus()?->getRealStatus());
        return $real !== null && in_array($real, self::PAID_INVOICE_REAL_STATUSES, true);
    }

    private function normalizeStatusValue(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return strtolower(trim($value));
    }

    public function syncItauPaymentStatus(Invoice $invoice, bool $promisePaid, bool $paid): void
    {
        // Paid/closed invoice must not be moved back by delayed promise/paid flags.
        if ($this->isInvoicePaidOrClosed($invoice) && !$paid) {
            return;
        }

        if ($promisePaid && !$this->isInvoicePaidOrClosed($invoice)) {
            $status = $this->statusService->discoveryStatus(
                'open',
                'waiting retrieve',
                'invoice'
            );

            $hasOrderUpdates = false;
            foreach ($invoice->getOrder() as $orders) {
                $order = $orders->getOrder();
                if ($order->getStatus()->getStatus() !== 'waiting payment') {
                    continue;
                }

                $order->setStatus($status);
                $order->setNotified(0);
                $this->manager->persist($order);
                $hasOrderUpdates = true;
            }

            if ($hasOrderUpdates) {
                $this->manager->flush();
            }
        }

        if ($paid) {
            $this->setPayed($invoice);
        }
    }

    public function isCanceledStatus(mixed $status): bool
    {
        if (!$status instanceof Status) {
            return false;
        }

        $normalizedStatus = strtolower(trim((string) $status->getStatus()));
        $normalizedRealStatus = strtolower(trim((string) $status->getRealStatus()));

        return in_array($normalizedStatus, ['canceled', 'cancelled'], true)
            || in_array($normalizedRealStatus, ['canceled', 'cancelled'], true);
    }

    /**
     * @return Invoice[]
     */
    public function cancelSingleOrderInvoicesForCanceledOrder(Order $order, Status $canceledStatus): array
    {
        if (!$this->isCanceledStatus($order->getStatus())) {
            return [];
        }

        $canceledInvoices = [];
        $targetOrderId = (int) ($order->getId() ?? 0);

        foreach ($order->getInvoice() as $orderInvoice) {
            if (!$orderInvoice instanceof OrderInvoice) {
                continue;
            }

            $invoice = $orderInvoice->getInvoice();
            if (!$invoice instanceof Invoice) {
                continue;
            }

            $invoiceOrders = $invoice->getOrder();
            if (!method_exists($invoiceOrders, 'count') || $invoiceOrders->count() !== 1) {
                continue;
            }

            $singleLink = method_exists($invoiceOrders, 'first')
                ? $invoiceOrders->first()
                : null;

            if (!$singleLink instanceof OrderInvoice) {
                continue;
            }

            $linkedOrder = $singleLink->getOrder();
            if (!$linkedOrder instanceof Order) {
                continue;
            }

            if ($targetOrderId > 0 && (int) ($linkedOrder->getId() ?? 0) !== $targetOrderId) {
                continue;
            }

            if ($this->isCanceledStatus($invoice->getStatus())) {
                continue;
            }

            $invoice->setStatus($canceledStatus);
            $canceledInvoices[] = $invoice;
        }

        return $canceledInvoices;
    }

    public function createInvoice(
        ?Order $order = null,
        ?People $payer = null,
        People $receiver,
        $price,
        Status $status,
        DateTime $dueDate,
        ?Wallet $source_wallet = null,
        ?Wallet $destination_wallet = null,
        $portion = 1,
        $installments = 1,
        $installment_id =  null,
        ?string $description = null
    ): Invoice {

        $paymentType = $this->manager->getRepository(PaymentType::class)->find(1);

        $invoice = new Invoice();
        $invoice->setPayer($payer);
        $invoice->setReceiver($receiver);
        $invoice->setPrice($price);
        $invoice->setDueDate($dueDate);
        $invoice->setSourceWallet($source_wallet);
        $invoice->setDestinationWallet($destination_wallet);
        $invoice->setPortion($portion);
        $invoice->setInstallments($installments);
        $invoice->setInstallmentId($installment_id);
        $invoice->setStatus($status);
        $invoice->setPaymentType($paymentType);
        $invoice->setDescription($description);
        $this->manager->persist($invoice);
        if ($order)
            $this->createOrderInvoice($order, $invoice, $price);
        $this->manager->flush();
        return $invoice;
    }

    public function createInvoiceByOrder(Order $order, $price, ?Status $status = null, DateTime $dueDate, ?Wallet $source_wallet = null, ?Wallet $destination_wallet = null, $portion = 1, $installments = 1, $installment_id =  null, ?string $description = null): Invoice
    {
        $financialOrder = $this->orderService->resolveFinancialOrder($order);

        if (!$source_wallet && !$destination_wallet)
            throw new Exception("Need a source or destination Wallet", 301);
        $status = $this->statusService->discoveryStatus(
            'pending',
            'waiting payment',
            'invoice'
        );
        return $this->createInvoice(
            $financialOrder,
            $financialOrder->getPayer() ?: $financialOrder->getClient(),
            $financialOrder->getProvider(),
            $price,
            $status,
            $dueDate,
            $source_wallet,
            $destination_wallet,
            $portion,
            $installments,
            $installment_id,
            $description
        );
    }

    protected function createOrderInvoice(Order $order, Invoice $invoice, $price = 0): OrderInvoice
    {

        $orderInvoice = $this->manager->getRepository(OrderInvoice::class)->findOneBy([
            'invoice' => $invoice,
            'order' =>  $order
        ]);

        if (!$orderInvoice)
            $orderInvoice = new OrderInvoice();
        $orderInvoice->setOrder($order);
        $orderInvoice->setInvoice($invoice);
        $orderInvoice->setRealPrice($price);

        $this->manager->persist($orderInvoice);
        $this->manager->flush();
        $this->payOrder($order);
        return $orderInvoice;
    }

    public function postPersist(Invoice $invoice)
    {
        if (!$this->request) return;
        $payload = json_decode($this->request->getContent());
        if (isset($payload->order)) {
            $order = $this->manager->getRepository(Order::class)->find(preg_replace('/\D/', '', $payload->order));
            $financialOrder = $this->orderService->resolveFinancialOrder($order);
            $this->createOrderInvoice($financialOrder, $invoice,  $invoice->getPrice());
        }
        //$this->braspagService->split($invoice);
        $this->refreshWalletValue($invoice);
        // api-platform-people#14: aggregate commission/royalties when services are wired
        $this->dispatchPeriodicReceivables($invoice);
    }

    /**
     * Optional hook for PeriodicReceivableDispatcher (api-platform-people#14).
     * Fail-open: missing wiring or exceptions must not break invoice creation.
     */
    private function dispatchPeriodicReceivables(Invoice $invoice): void
    {
        $dispatcher = $this->periodicReceivableDispatcher;
        if ($dispatcher === null || !is_object($dispatcher) || !method_exists($dispatcher, 'dispatch')) {
            return;
        }
        try {
            $dispatcher->dispatch($invoice);
        } catch (\Throwable $e) {
            // Fail-open — log only when a logger becomes available on this service
        }
    }
    private function refreshWalletValue(Invoice $invoice)
    {
        $destination_wallet = $invoice->getDestinationWallet();
        $souce_wallet = $invoice->getSourceWallet();

        if ($destination_wallet) {
            $destination_wallet->setBalance($destination_wallet->getBalance() + $invoice->getPrice());
            $this->manager->persist($destination_wallet);
        }

        if ($souce_wallet) {
            $souce_wallet->setBalance($souce_wallet->getBalance() - $invoice->getPrice());
            $this->manager->persist($souce_wallet);
        }

        $this->manager->flush();
    }

    public function payOrder(Order $order)
    {
        $order = $this->manager->getRepository(Order::class)->find($order->getId());
        $financialOrder = $this->orderService->resolveFinancialOrder($order);
        $orderStatus = $financialOrder->getStatus()->getRealStatus();
        if ($orderStatus == 'canceled') return;
        $paidValue = 0;
        foreach ($financialOrder->getInvoice() as $orderInvoice) {
            $invoice = $orderInvoice->getInvoice();
            if ($invoice->getstatus()->getRealStatus() == 'closed')
                $paidValue += $invoice->getPrice();
        }

        if ($paidValue > 0 && $paidValue >= $financialOrder->getPrice()) {
            $visitedOrderIds = [];
            $convertedSaleOrders = [];
            $this->markOrderTreeAsPaid($financialOrder, $visitedOrderIds, $convertedSaleOrders,
                TabConsumptionPriceCalculator::supports($financialOrder));
            $this->manager->flush();

            foreach ($convertedSaleOrders as $convertedSaleOrder) {
                $this->orderService->dispatchOrderCreated($convertedSaleOrder);
            }
        }
    }

    private function markOrderTreeAsPaid(
        Order $order,
        array &$visitedOrderIds = [],
        array &$convertedSaleOrders = [],
        bool $tabSettlement = false
    ): void
    {
        // Only this settlement path excludes unsent/canceled children. Standalone cart payment still promotes.
        if ($tabSettlement && (
            in_array(strtolower(trim((string) $order->getStatus()?->getRealStatus())), ['canceled', 'cancelled'], true)
            || !in_array(strtolower(trim((string) $order->getOrderType())), ['tab', 'sale'], true)
        )) return;
        if (!$order->getId() || isset($visitedOrderIds[$order->getId()])) {
            return;
        }

        $visitedOrderIds[$order->getId()] = true;
        $keepClosed = $tabSettlement && strtolower(trim((string) $order->getStatus()?->getRealStatus())) === 'closed';
        if (!$keepClosed) {
            if ($this->orderService->convertDraftOrderToSale($order)) {
                $convertedSaleOrders[$order->getId()] = $order;
            }

            // Preserve fulfillment rules and already-closed history while visiting eligible descendants.
            $order->setStatus($this->orderService->resolvePostPaymentStatus($order));
            $this->manager->persist($order);
            $this->orderProductQueueService->syncByOrderStatus($order);
        }

        $linkedOrders = $this->manager->getRepository(Order::class)->findBy([
            'mainOrderId' => $order->getId(),
        ]);

        foreach ($linkedOrders as $linkedOrder) {
            if (!$linkedOrder instanceof Order) {
                continue;
            }

            $this->markOrderTreeAsPaid($linkedOrder, $visitedOrderIds, $convertedSaleOrders, $tabSettlement);
        }
    }

    public function securityFilter(QueryBuilder $queryBuilder, $resourceClass = null, $applyTo = null, $rootAlias = null): void
    {
        // The current request, not the one of construction time: in a worker this service is built before
        // the job pushes its request (MCP queries of the AI, app-community#1768).
        $query = ($this->requestStack->getCurrentRequest() ?? $this->request)?->query ?? new InputBag();


        $companies = array_map(
            static fn (People $company): int => (int) $company->getId(),
            $this->peopleService->getMyCompanies()
        );

        if ($companies === []) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }

        if ($order = $query->get('orderId', null)) {
            $queryBuilder->join(sprintf('%s.order', $rootAlias), 'OrderInvoice');
            $queryBuilder->andWhere(sprintf('OrderInvoice.order IN(:order)', $rootAlias, $rootAlias));
            $queryBuilder->setParameter('order', $order);
        }

        $queryBuilder->andWhere(sprintf('(%s.payer IN(:companies) OR %s.receiver IN(:companies))', $rootAlias, $rootAlias));
        $queryBuilder->setParameter('companies', $companies);

        if ($payer = $query->get('payer', null)) {
            $queryBuilder->andWhere(sprintf('%s.payer IN(:payer)', $rootAlias));
            $queryBuilder->setParameter('payer', (int) preg_replace("/[^0-9]/", "", $payer));
        }

        if ($receiver = $query->get('receiver', null)) {
            $queryBuilder->andWhere(sprintf('%s.receiver IN(:receiver)', $rootAlias));
            $queryBuilder->setParameter('receiver', (int) preg_replace("/[^0-9]/", "", $receiver));
        }

        $ownTransfers = $query->get('ownTransfers', null);
        if (in_array($ownTransfers, ['1', 1, true, 'true'], true)) {
            $queryBuilder->andWhere(sprintf('%s.payer = %s.receiver', $rootAlias, $rootAlias));
        }

        $excludeOwnTransfers = $query->get('excludeOwnTransfers', null);
        if (in_array($excludeOwnTransfers, ['1', 1, true, 'true'], true)) {
            $queryBuilder->andWhere(sprintf('(%s.payer IS NULL OR %s.receiver IS NULL OR %s.payer <> %s.receiver)', $rootAlias, $rootAlias, $rootAlias, $rootAlias));
        }
    }


    /**
     * Marks unpaid/non-canceled invoices past dueDate as overdue (em atraso).
     * Idempotent: skips invoices already overdue/closed/canceled.
     *
     * @return array{updated: int, skipped: int, errors: int}
     */


}
