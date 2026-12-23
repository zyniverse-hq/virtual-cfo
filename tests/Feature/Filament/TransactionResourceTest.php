<?php

use App\Enums\MappingType;
use App\Enums\MatchMethod;
use App\Enums\MatchStatus;
use App\Enums\ReconciliationStatus;
use App\Enums\StatementType;
use App\Filament\Resources\TransactionResource;
use App\Filament\Resources\TransactionResource\Pages\ListTransactions;
use App\Jobs\MatchTransactionHeads;
use App\Models\AccountHead;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\CreditCard;
use App\Models\ImportedFile;
use App\Models\ReconciliationMatch;
use App\Models\Transaction;
use App\Services\TallyExport\TallyExportService;
use Illuminate\Support\Facades\Queue;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Livewire\livewire;

describe('TransactionResource', function () {
    beforeEach(function () {
        asUser();
    });

    it('can render the list page', function () {
        livewire(ListTransactions::class)->assertSuccessful();
    });

    it('can list transactions', function () {
        $transactions = Transaction::factory()->count(3)->create();

        livewire(ListTransactions::class)
            ->assertCanSeeTableRecords($transactions);
    });

    it('can filter by mapping type', function () {
        $head = AccountHead::factory()->create();
        $mapped = Transaction::factory()->mapped($head)->create();
        $unmapped = Transaction::factory()->unmapped()->create();

        livewire(ListTransactions::class)
            ->filterTable('mapping_type', MappingType::Unmapped->value)
            ->assertCanSeeTableRecords([$unmapped])
            ->assertCanNotSeeTableRecords([$mapped]);
    });

    it('can filter by imported file', function () {
        $file1 = ImportedFile::factory()->create();
        $file2 = ImportedFile::factory()->create();
        $t1 = Transaction::factory()->for($file1, 'importedFile')->create();
        $t2 = Transaction::factory()->for($file2, 'importedFile')->create();

        livewire(ListTransactions::class)
            ->filterTable('imported_file_id', $file1->id)
            ->assertCanSeeTableRecords([$t1])
            ->assertCanNotSeeTableRecords([$t2]);
    });

    it('imported file filter options show display_name not original_filename', function () {
        $file = ImportedFile::factory()->create([
            'original_filename' => 'hdfc_cc_jan25.pdf',
            'display_name' => 'HDFC Regalia Jan 2025',
        ]);
        Transaction::factory()->for($file, 'importedFile')->create();

        $filter = livewire(ListTransactions::class)
            ->assertTableFilterExists('imported_file_id')
            ->instance()
            ->getTable()
            ->getFilter('imported_file_id');

        expect($filter->getFormField()->getOptionsForJs())->toBe([
            ['label' => 'HDFC Regalia Jan 2025', 'value' => (string) $file->id, 'isDisabled' => false],
        ]);
    });

    it('uses Transaction model', function () {
        expect(TransactionResource::getModel())->toBe(Transaction::class);
    });

    it('has a currency column in the table', function () {
        livewire(ListTransactions::class)
            ->assertTableColumnExists('currency');
    });

    it('can bulk assign account head to selected transactions', function () {
        $head = AccountHead::factory()->create();
        $file = ImportedFile::factory()->completed(totalRows: 3, mappedRows: 0)->create();
        $transactions = Transaction::factory()
            ->count(3)
            ->unmapped()
            ->for($file, 'importedFile')
            ->create();

        livewire(ListTransactions::class)
            ->callTableBulkAction('bulk_assign_head', $transactions, [
                'account_head_id' => $head->id,
            ]);

        foreach ($transactions as $transaction) {
            $transaction->refresh();
            expect($transaction->account_head_id)->toBe($head->id)
                ->and($transaction->mapping_type)->toBe(MappingType::Manual)
                ->and($transaction->ai_confidence)->toBeNull();
        }

        // File mapped_rows should be updated
        $file->refresh();
        expect($file->mapped_rows)->toBe(3);
    });

    it('assign head action updates a single transaction to manual mapping', function () {
        $head = AccountHead::factory()->create();
        $file = ImportedFile::factory()->completed(totalRows: 1, mappedRows: 0)->create();
        $transaction = Transaction::factory()
            ->unmapped()
            ->for($file, 'importedFile')
            ->create();

        livewire(ListTransactions::class)
            ->callTableAction('assign_head', $transaction, [
                'account_head_id' => $head->id,
            ]);

        $transaction->refresh();
        expect($transaction->account_head_id)->toBe($head->id)
            ->and($transaction->mapping_type)->toBe(MappingType::Manual)
            ->and($transaction->ai_confidence)->toBeNull();

        // File mapped_rows should be updated
        $file->refresh();
        expect($file->mapped_rows)->toBe(1);
    });

    it('run AI matching header action dispatches MatchTransactionHeads jobs', function () {
        Queue::fake();

        $fileWithUnmapped = ImportedFile::factory()->completed()->create();
        Transaction::factory()
            ->unmapped()
            ->for($fileWithUnmapped, 'importedFile')
            ->create();

        $fileFullyMapped = ImportedFile::factory()->completed()->create();
        Transaction::factory()
            ->mapped()
            ->for($fileFullyMapped, 'importedFile')
            ->create();

        livewire(ListTransactions::class)
            ->callTableAction('run_ai_matching');

        // Job should be dispatched for the file with unmapped transactions
        Queue::assertPushed(MatchTransactionHeads::class, function (MatchTransactionHeads $job) use ($fileWithUnmapped) {
            return $job->importedFile->id === $fileWithUnmapped->id;
        });

        // Job should NOT be dispatched for the file with all mapped transactions
        Queue::assertNotPushed(MatchTransactionHeads::class, function (MatchTransactionHeads $job) use ($fileFullyMapped) {
            return $job->importedFile->id === $fileFullyMapped->id;
        });
    });

    describe('export actions respect active table filters', function () {
        it('tally export exports only transactions matching active account head filter', function () {
            $head = AccountHead::factory()->create();
            $other = AccountHead::factory()->create();

            Transaction::factory()->count(3)->mapped($head)->create(['date' => now()]);
            Transaction::factory()->count(2)->mapped($other)->create(['date' => now()]);

            $capturedTransactions = null;
            $mock = Mockery::mock(TallyExportService::class);
            $mock->shouldReceive('exportTransactions')
                ->once()
                ->andReturnUsing(function ($transactions) use (&$capturedTransactions) {
                    $capturedTransactions = $transactions;

                    return '<?xml version="1.0"?><ENVELOPE></ENVELOPE>';
                });
            app()->instance(TallyExportService::class, $mock);

            livewire(ListTransactions::class)
                ->filterTable('account_head_id', $head->id)
                ->callTableAction('export_tally', data: [
                    'from' => now()->subMonth()->toDateString(),
                    'until' => now()->addDay()->toDateString(),
                ])
                ->assertHasNoTableActionErrors();

            expect($capturedTransactions)->toHaveCount(3)
                ->and($capturedTransactions->pluck('account_head_id')->unique()->first())->toBe($head->id);
        });

        it('csv export action succeeds with active account head filter applied', function () {
            Excel::fake();

            $head = AccountHead::factory()->create();
            $other = AccountHead::factory()->create();

            Transaction::factory()->count(3)->mapped($head)->create();
            Transaction::factory()->count(2)->mapped($other)->create();

            livewire(ListTransactions::class)
                ->filterTable('account_head_id', $head->id)
                ->callTableAction('export_csv', data: ['from' => null, 'until' => null])
                ->assertHasNoTableActionErrors();
        });

        it('excel export action succeeds with active account head filter applied', function () {
            Excel::fake();

            $head = AccountHead::factory()->create();
            $other = AccountHead::factory()->create();

            Transaction::factory()->count(3)->mapped($head)->create();
            Transaction::factory()->count(2)->mapped($other)->create();

            livewire(ListTransactions::class)
                ->filterTable('account_head_id', $head->id)
                ->callTableAction('export_excel', data: ['from' => null, 'until' => null])
                ->assertHasNoTableActionErrors();
        });
    });

    it('can match a bank transaction to an invoice via match_invoice action', function () {
        $bankFile = ImportedFile::factory()->completed()->create([
            'statement_type' => StatementType::Bank,
        ]);
        $invoiceFile = ImportedFile::factory()->completed()->create([
            'statement_type' => StatementType::Invoice,
        ]);

        $bankTxn = Transaction::factory()->debit(10000.00)->create([
            'imported_file_id' => $bankFile->id,
            'description' => 'NEFT-Vendor Payment',
            'reconciliation_status' => ReconciliationStatus::Unreconciled,
        ]);

        $invoiceTxn = Transaction::factory()->debit(10000.00)->create([
            'imported_file_id' => $invoiceFile->id,
            'description' => 'INV/001 - Test Vendor',
            'reconciliation_status' => ReconciliationStatus::Unreconciled,
        ]);

        livewire(ListTransactions::class)
            ->callTableAction('match_invoice', $bankTxn, [
                'invoice_transaction_ids' => [$invoiceTxn->id],
            ]);

        expect(ReconciliationMatch::count())->toBe(1);

        $match = ReconciliationMatch::first();
        expect($match->bank_transaction_id)->toBe($bankTxn->id)
            ->and($match->invoice_transaction_id)->toBe($invoiceTxn->id)
            ->and($match->match_method)->toBe(MatchMethod::Manual)
            ->and($match->status)->toBe(MatchStatus::Confirmed);

        $bankTxn->refresh();
        $invoiceTxn->refresh();
        expect($bankTxn->reconciliation_status)->toBe(ReconciliationStatus::Matched)
            ->and($invoiceTxn->reconciliation_status)->toBe(ReconciliationStatus::Matched);
    });

    it('can filter by bank account id using statement type subfilter', function () {
        $tenantId = tenant()->id;

        $bankAccount1 = BankAccount::factory()->create(['company_id' => $tenantId]);
        $bankAccount2 = BankAccount::factory()->create(['company_id' => $tenantId]);

        $bankFile1 = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'bank_account_id' => $bankAccount1->id,
            'company_id' => $tenantId,
        ]);
        $bankFile2 = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'bank_account_id' => $bankAccount2->id,
            'company_id' => $tenantId,
        ]);
        $t1 = Transaction::factory()->for($bankFile1, 'importedFile')->create([
            'company_id' => $tenantId,
        ]);
        $t2 = Transaction::factory()->for($bankFile2, 'importedFile')->create([
            'company_id' => $tenantId,
        ]);

        // Foreign company records — should be invisible due to Filament tenant scoping
        $foreignCompany = Company::factory()->create();
        $foreignBankAccount = BankAccount::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignBankFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'bank_account_id' => $foreignBankAccount->id,
            'company_id' => $foreignCompany->id,
        ]);
        $foreignT = Transaction::factory()->for($foreignBankFile, 'importedFile')->create([
            'company_id' => $foreignCompany->id,
        ]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::Bank->value,
                'bank_account_id' => $bankAccount1->id,
            ])
            ->assertCanSeeTableRecords([$t1])
            ->assertCanNotSeeTableRecords([$t2])
            ->assertCanNotSeeTableRecords([$foreignT]);
    });

    it('can filter by credit card id using statement type subfilter', function () {
        $tenantId = tenant()->id;

        $card1 = CreditCard::factory()->create(['company_id' => $tenantId]);
        $card2 = CreditCard::factory()->create(['company_id' => $tenantId]);

        $cardFile1 = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'credit_card_id' => $card1->id,
            'company_id' => $tenantId,
        ]);
        $cardFile2 = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'credit_card_id' => $card2->id,
            'company_id' => $tenantId,
        ]);
        $t1 = Transaction::factory()->for($cardFile1, 'importedFile')->create([
            'company_id' => $tenantId,
        ]);
        $t2 = Transaction::factory()->for($cardFile2, 'importedFile')->create([
            'company_id' => $tenantId,
        ]);

        // Foreign company records — should be invisible due to Filament tenant scoping
        $foreignCompany = Company::factory()->create();
        $foreignCard = CreditCard::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignCardFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'credit_card_id' => $foreignCard->id,
            'company_id' => $foreignCompany->id,
        ]);
        $foreignT = Transaction::factory()->for($foreignCardFile, 'importedFile')->create([
            'company_id' => $foreignCompany->id,
        ]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::CreditCard->value,
                'credit_card_id' => $card1->id,
            ])
            ->assertCanSeeTableRecords([$t1])
            ->assertCanNotSeeTableRecords([$t2])
            ->assertCanNotSeeTableRecords([$foreignT]);
    });

    it('shows all statement types when the type subfilter is left blank', function () {
        $tenantId = tenant()->id;

        $bankFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'company_id' => $tenantId,
        ]);
        $cardFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'company_id' => $tenantId,
        ]);
        $bankTxn = Transaction::factory()->for($bankFile, 'importedFile')->create(['company_id' => $tenantId]);
        $cardTxn = Transaction::factory()->for($cardFile, 'importedFile')->create(['company_id' => $tenantId]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', ['value' => ''])
            ->assertCanSeeTableRecords([$bankTxn, $cardTxn]);
    });

    it('resolves a StatementType enum instance as the filter value', function () {
        $tenantId = tenant()->id;

        $card = CreditCard::factory()->create(['company_id' => $tenantId]);
        $cardFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'credit_card_id' => $card->id,
            'company_id' => $tenantId,
        ]);
        $bankFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'company_id' => $tenantId,
        ]);
        $cardTxn = Transaction::factory()->for($cardFile, 'importedFile')->create(['company_id' => $tenantId]);
        $bankTxn = Transaction::factory()->for($bankFile, 'importedFile')->create(['company_id' => $tenantId]);

        // The Select's EnumStateCast hands the closures a StatementType instance, not a string.
        livewire(ListTransactions::class)
            ->filterTable('statement_type', ['value' => StatementType::CreditCard])
            ->assertCanSeeTableRecords([$cardTxn])
            ->assertCanNotSeeTableRecords([$bankTxn]);
    });

    it('does not crash when the statement type filter value is invalid', function () {
        $tenantId = tenant()->id;

        $file = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'company_id' => $tenantId,
        ]);
        $txn = Transaction::factory()->for($file, 'importedFile')->create(['company_id' => $tenantId]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', ['value' => 'not-a-real-type'])
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$txn]);
    });

    it('renders both the type and card indicators when a card subfilter is applied', function () {
        $tenantId = tenant()->id;

        $card = CreditCard::factory()->create(['company_id' => $tenantId, 'name' => 'HDFC Platinum']);
        $cardFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'credit_card_id' => $card->id,
            'company_id' => $tenantId,
        ]);
        Transaction::factory()->for($cardFile, 'importedFile')->create(['company_id' => $tenantId]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::CreditCard->value,
                'credit_card_id' => $card->id,
            ])
            ->assertSuccessful()
            ->assertSee(StatementType::CreditCard->getLabel())
            ->assertSee('Card: HDFC Platinum');
    });

    it('does not leak another company credit card name through the filter indicator', function () {
        $tenantId = tenant()->id;

        $ownFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'company_id' => $tenantId,
        ]);
        $ownTxn = Transaction::factory()->for($ownFile, 'importedFile')->create(['company_id' => $tenantId]);

        $foreignCompany = Company::factory()->create();
        $foreignCard = CreditCard::factory()->create([
            'company_id' => $foreignCompany->id,
            'name' => 'Rival Amex Corporate',
        ]);

        expect($foreignCard->company_id)->toBe($foreignCompany->id);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::CreditCard->value,
                'credit_card_id' => $foreignCard->id,
            ])
            ->assertSuccessful()
            ->assertDontSee('Rival Amex Corporate')
            ->assertCanSeeTableRecords([$ownTxn]);
    });

    it('ignores an invisible bank account subfilter instead of filtering by it', function () {
        $foreignCompany = Company::factory()->create();
        $foreignBankAccount = BankAccount::factory()->create(['name' => 'Rival Current Account']);

        // BankAccountResource is tenant-scoped, so Filament's admin_tenancy hook forces
        // company_id to the tenant on insert. Reassign it at the query level to build a
        // genuinely foreign record. Note the global scope means a foreign id could never
        // leak a name here — what this test pins down is that the query ignores it.
        BankAccount::withoutGlobalScopes()
            ->whereKey($foreignBankAccount->id)
            ->update(['company_id' => $foreignCompany->id]);

        expect(BankAccount::withoutGlobalScopes()->find($foreignBankAccount->id)->company_id)
            ->toBe($foreignCompany->id);

        $tenantId = tenant()->id;

        $ownFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'company_id' => $tenantId,
        ]);
        $ownTxn = Transaction::factory()->for($ownFile, 'importedFile')->create(['company_id' => $tenantId]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::Bank->value,
                'bank_account_id' => $foreignBankAccount->id,
            ])
            ->assertSuccessful()
            ->assertDontSee('Rival Current Account')
            ->assertCanSeeTableRecords([$ownTxn]);
    });

    it('ignores a non-numeric card subfilter value instead of crashing the page', function () {
        $tenantId = tenant()->id;

        $cardFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'company_id' => $tenantId,
        ]);
        $bankFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'company_id' => $tenantId,
        ]);
        $cardTxn = Transaction::factory()->for($cardFile, 'importedFile')->create(['company_id' => $tenantId]);
        $bankTxn = Transaction::factory()->for($bankFile, 'importedFile')->create(['company_id' => $tenantId]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::CreditCard->value,
                'credit_card_id' => 'not-an-id',
            ])
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$cardTxn])
            ->assertCanNotSeeTableRecords([$bankTxn]);
    });

    it('ignores a non-numeric bank subfilter value instead of crashing the page', function () {
        $tenantId = tenant()->id;

        $bankFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'company_id' => $tenantId,
        ]);
        $cardFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'company_id' => $tenantId,
        ]);
        $bankTxn = Transaction::factory()->for($bankFile, 'importedFile')->create(['company_id' => $tenantId]);
        $cardTxn = Transaction::factory()->for($cardFile, 'importedFile')->create(['company_id' => $tenantId]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::Bank->value,
                'bank_account_id' => 'not-an-id',
            ])
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$bankTxn])
            ->assertCanNotSeeTableRecords([$cardTxn]);
    });

    it('ignores a card subfilter value too large for a bigint column', function () {
        $tenantId = tenant()->id;

        $cardFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'company_id' => $tenantId,
        ]);
        $cardTxn = Transaction::factory()->for($cardFile, 'importedFile')->create(['company_id' => $tenantId]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::CreditCard->value,
                'credit_card_id' => '9999999999999999999999',
            ])
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$cardTxn]);
    });

    it('shows the indicator for a soft deleted card so the filter stays removable', function () {
        $tenantId = tenant()->id;

        $card = CreditCard::factory()->create(['company_id' => $tenantId, 'name' => 'Retired ICICI Card']);
        $cardFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'credit_card_id' => $card->id,
            'company_id' => $tenantId,
        ]);
        Transaction::factory()->for($cardFile, 'importedFile')->create(['company_id' => $tenantId]);

        $card->delete();

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::CreditCard->value,
                'credit_card_id' => $card->id,
            ])
            ->assertSuccessful()
            ->assertSee('Card: Retired ICICI Card');
    });

    it('shows the indicator for a soft deleted bank account so the filter stays removable', function () {
        $tenantId = tenant()->id;

        $bankAccount = BankAccount::factory()->create([
            'company_id' => $tenantId,
            'name' => 'Closed HDFC Account',
        ]);
        $bankFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'bank_account_id' => $bankAccount->id,
            'company_id' => $tenantId,
        ]);
        Transaction::factory()->for($bankFile, 'importedFile')->create(['company_id' => $tenantId]);

        $bankAccount->delete();

        livewire(ListTransactions::class)
            ->filterTable('statement_type', [
                'value' => StatementType::Bank->value,
                'bank_account_id' => $bankAccount->id,
            ])
            ->assertSuccessful()
            ->assertSee('Bank: Closed HDFC Account');
    });

    it('filters by type alone when no card or bank subfilter is chosen', function () {
        $tenantId = tenant()->id;

        $cardFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::CreditCard,
            'company_id' => $tenantId,
        ]);
        $bankFile = ImportedFile::factory()->create([
            'statement_type' => StatementType::Bank,
            'company_id' => $tenantId,
        ]);
        $cardTxn = Transaction::factory()->for($cardFile, 'importedFile')->create(['company_id' => $tenantId]);
        $bankTxn = Transaction::factory()->for($bankFile, 'importedFile')->create(['company_id' => $tenantId]);

        livewire(ListTransactions::class)
            ->filterTable('statement_type', ['value' => StatementType::CreditCard->value])
            ->assertCanSeeTableRecords([$cardTxn])
            ->assertCanNotSeeTableRecords([$bankTxn]);
    });
});
