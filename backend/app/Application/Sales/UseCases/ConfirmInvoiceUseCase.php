<?php

declare(strict_types=1);

namespace App\Application\Sales\UseCases;

use App\Domain\Sales\Entities\Invoice;
use App\Domain\Sales\Repositories\InvoiceRepositoryInterface;
use App\Domain\Inventory\Repositories\ProductRepositoryInterface;
use App\Domain\Accounting\Repositories\JournalEntryRepositoryInterface;
use App\Domain\Accounting\Entities\JournalEntry;
use App\Domain\Accounting\Entities\JournalEntryLine;
use App\Jobs\SubmitZatcaInvoiceJob;
use Illuminate\Support\Facades\DB;

class ConfirmInvoiceUseCase
{
    public function __construct(
        private InvoiceRepositoryInterface $invoiceRepository,
        private ProductRepositoryInterface $productRepository,
        private JournalEntryRepositoryInterface $journalEntryRepository,
    ) {}

    public function execute(string $invoiceId, string $userId): void
    {
        DB::transaction(function () use ($invoiceId, $userId) {
            $invoice = $this->invoiceRepository->findById($invoiceId);
            if (!$invoice) {
                throw new \DomainException("Invoice not found.");
            }

            if ($invoice->getStatus() !== 'pending_approval' && $invoice->getStatus() !== 'draft') {
                throw new \DomainException("Invoice cannot be confirmed in its current state.");
            }

            // Change status
            $invoice->confirm();
            $this->invoiceRepository->update($invoice);

            // 7. Deduct stock for each item
            foreach ($invoice->getItems() as $item) {
                $currentStock = $this->productRepository->getStockLevel(
                    $item->getProductId(),
                    $invoice->getWarehouseId()
                );

                if ($currentStock < $item->getQuantity()) {
                    throw new \DomainException("Insufficient stock for product: {$item->getProductId()}");
                }

                $this->productRepository->adjustStock(
                    $item->getProductId(),
                    $invoice->getWarehouseId(),
                    -$item->getQuantity(),
                    $item->getUnitPrice()
                );
            }

            // Handle Customer Balance and Treasury Safe
            $totalAmount = $invoice->getTotal();
            $paidAmount = $invoice->getType() === 'cash' ? $totalAmount : $invoice->getPaidAmount();
            
            if ($invoice->getCustomerId()) {
                $customer = \App\Infrastructure\Eloquent\Models\CustomerModel::find($invoice->getCustomerId());
                if ($customer) {
                    if ($invoice->getType() === 'credit') {
                        $due = $totalAmount - $paidAmount;
                        $customer->balance += $due;
                    }
                    
                    // CRM Loyalty Calculation
                    $earnedPoints = floor($totalAmount / 10);
                    $customer->loyalty_points += $earnedPoints;
                    
                    if ($customer->loyalty_points >= 1000) {
                        $customer->segment = 'VIP';
                    } elseif ($customer->loyalty_points >= 500) {
                        $customer->segment = 'Gold';
                    } elseif (!$customer->segment) {
                        $customer->segment = 'Regular';
                    }

                    $customer->save();
                }
            }
            
            if ($paidAmount > 0) {
                // Deposit to safe
                $safeId = \Illuminate\Support\Facades\DB::connection('tenant')->table('safe_users')
                    ->where('user_id', $userId)
                    ->where('is_primary', true)
                    ->value('safe_id');
                    
                if (!$safeId) {
                    // Fallback to first cash safe
                    $safeId = \App\Infrastructure\Eloquent\Models\SafeModel::where('type', 'cash')->value('id');
                }

                if ($safeId) {
                    $safe = \App\Infrastructure\Eloquent\Models\SafeModel::find($safeId);
                    if ($safe) {
                        $safe->balance += $paidAmount;
                        $safe->save();
                        
                        \App\Infrastructure\Eloquent\Models\SafeTransactionModel::create([
                            'id' => \Illuminate\Support\Str::uuid()->toString(),
                            'safe_id' => $safe->id,
                            'type' => 'deposit',
                            'amount' => $paidAmount,
                            'description' => 'إيداع نقدي لفاتورة مبيعات رقم: ' . $invoice->getInvoiceNumber(),
                            'reference_type' => 'sales_invoice',
                            'reference_id' => $invoice->getId(),
                            'created_by' => $userId,
                            'transaction_date' => now(),
                        ]);
                    }
                }
            }

            // 8. Create automatic journal entry
            $this->createJournalEntry($invoice, $userId);

            // 9. Dispatch ZATCA Phase 2
            $tenantId = app('currentTenant')->id ?? 'tenant_context';
            SubmitZatcaInvoiceJob::dispatch($invoice->getId(), $tenantId);
        });
    }

    private function createJournalEntry(Invoice $invoice, string $userId): void
    {
        $entryNumber = $this->journalEntryRepository->getNextEntryNumber();

        $journalEntry = new JournalEntry(
            id: null,
            entryNumber: $entryNumber,
            date: new \DateTimeImmutable(),
            description: "Sales Invoice: {$invoice->getInvoiceNumber()}",
            isPosted: false,
            referenceType: 'invoice',
            referenceId: $invoice->getId(),
            createdBy: $userId,
        );

        $paidAmount = $invoice->getPaidAmount();
        $dueAmount = $invoice->getTotal() - $paidAmount;

        if ($paidAmount > 0) {
            $journalEntry->addLine(new JournalEntryLine(
                id: null,
                journalEntryId: '',
                accountId: 'CASH_ACCOUNT_ID',
                debit: $paidAmount,
                credit: 0,
                description: 'Cash payment for sales',
            ));
        }

        if ($dueAmount > 0) {
            $journalEntry->addLine(new JournalEntryLine(
                id: null,
                journalEntryId: '',
                accountId: 'AR_ACCOUNT_ID',
                debit: $dueAmount,
                credit: 0,
                description: 'Credit sales - Accounts Receivable',
            ));
        }

        $journalEntry->addLine(new JournalEntryLine(
            id: null,
            journalEntryId: '',
            accountId: 'REVENUE_ACCOUNT_ID',
            debit: 0,
            credit: $invoice->getSubtotal() - $invoice->getDiscountAmount(),
            description: 'Sales revenue',
        ));

        if ($invoice->getVatAmount() > 0) {
            $journalEntry->addLine(new JournalEntryLine(
                id: null,
                journalEntryId: '',
                accountId: 'VAT_PAYABLE_ACCOUNT_ID',
                debit: 0,
                credit: $invoice->getVatAmount(),
                description: 'VAT payable',
            ));
        }

        $journalEntry->post();
        $this->journalEntryRepository->create($journalEntry);
    }
}
