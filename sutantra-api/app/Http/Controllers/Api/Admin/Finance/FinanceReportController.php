<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\FinanceTransaction;
use App\Support\IndianFormat;
use App\Services\Finance\CsvReport;
use App\Services\Finance\FinanceLedgerService;
use App\Services\Finance\FinanceReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Read-only financial reports. Each report has one computation and two renderings:
 * a JSON envelope for the admin UI and an Excel-compatible CSV download when
 * `format=csv` is requested. No new packages are used.
 */
class FinanceReportController extends Controller
{
    public function __construct(
        private readonly FinanceReportService $reports,
        private readonly FinanceLedgerService $ledger
    ) {
    }

    public function pnl(Request $request): JsonResponse|StreamedResponse
    {
        $data = $this->validate($request, $this->periodRules());
        [$from, $to] = $this->resolvePeriod($data);
        $report = $this->reports->pnl($from, $to);

        if ($this->wantsCsv($data)) {
            return CsvReport::response(
                CsvReport::filename('profit-and-loss', $from, $to),
                ['Section', 'Line Item', 'Amount (₹)'],
                $this->lineRows($report['lines'])
            );
        }

        return $this->json($report, $from, $to);
    }

    public function balanceSheet(Request $request): JsonResponse|StreamedResponse
    {
        $data = $this->validate($request, [
            'as_of' => ['nullable', 'date'],
            'format' => ['nullable', Rule::in(['json', 'csv'])],
        ]);
        $asOf = $data['as_of'] ?? null;
        $report = $this->reports->balanceSheet($asOf);

        if ($this->wantsCsv($data)) {
            return CsvReport::response(
                CsvReport::filename('balance-sheet', $asOf, null),
                ['Section', 'Line Item', 'Amount (₹)'],
                $this->lineRows($report['lines'])
            );
        }

        return $this->json($report, $asOf, $asOf);
    }

    public function cashFlow(Request $request): JsonResponse|StreamedResponse
    {
        $data = $this->validate($request, $this->periodRules());
        [$from, $to] = $this->resolvePeriod($data);
        $report = $this->reports->cashFlow($from, $to);

        if ($this->wantsCsv($data)) {
            return CsvReport::response(
                CsvReport::filename('cash-flow', $from, $to),
                ['Section', 'Line Item', 'Amount (₹)'],
                $this->lineRows($report['lines'])
            );
        }

        return $this->json($report, $from, $to);
    }

    public function ledger(Request $request): JsonResponse|StreamedResponse
    {
        $data = $this->validate($request, array_merge($this->periodRules(), [
            'account_id' => ['nullable', 'integer', 'exists:finance_accounts,id'],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'category' => ['nullable', Rule::in(FinanceLedgerService::SUPER_ADMIN_CATEGORIES)],
            'direction' => ['nullable', Rule::in([
                FinanceTransaction::DIRECTION_DEBIT,
                FinanceTransaction::DIRECTION_CREDIT,
            ])],
        ]));

        [$from, $to] = $this->resolvePeriod($data);
        $filters = $data;
        $filters['from'] = $from;
        $filters['to'] = $to;
        unset($filters['financial_year'], $filters['quarter'], $filters['format']);
        $rows = $this->reports->ledgerRows($filters);

        if ($this->wantsCsv($data)) {
            $csvRows = array_map(static fn (array $row): array => [
                $row['transactionNumber'],
                IndianFormat::date($row['transactionDate']),
                $row['accountName'],
                $row['partnerName'],
                $row['category'],
                $row['direction'],
                IndianFormat::amount($row['amount']),
                $row['description'],
                $row['recordedBy'],
                $row['isReversal'],
            ], $rows);

            return CsvReport::response(
                CsvReport::filename('ledger-register', $from, $to),
                [
                    'Transaction Number', 'Date', 'Account', 'Partner', 'Category',
                    'Direction', 'Amount (₹)', 'Description', 'Recorded By', 'Is Reversal',
                ],
                $csvRows
            );
        }

        return response()->json([
            'success' => true,
            'data' => $rows,
            'meta' => ['count' => count($rows)],
            'financialYear' => IndianFormat::financialYear($to ?? $from ?? null),
        ]);
    }

    public function partners(Request $request): JsonResponse|StreamedResponse
    {
        $data = $this->validate($request, $this->periodRules());
        [$from, $to] = $this->resolvePeriod($data);
        $report = $this->reports->partnerStatements($from, $to);

        if ($this->wantsCsv($data)) {
            $rows = [];

            foreach ($report as $statement) {
                foreach ($statement['lines'] as $line) {
                    $rows[] = [
                        $statement['partnerName'],
                        $line['category'],
                        IndianFormat::amount($line['inflow']),
                        IndianFormat::amount($line['outflow']),
                        IndianFormat::amount($line['net']),
                    ];
                }

                $rows[] = [$statement['partnerName'], 'RECOGNIZED_PARTNER_EXPENSES', '', '', IndianFormat::amount($statement['recognizedPartnerExpenses'] ?? '0.00')];
                $rows[] = [$statement['partnerName'], 'PARTNER_EXPENSE_PAYABLE', '', '', IndianFormat::amount($statement['partnerExpensePayable'] ?? '0.00')];
                $rows[] = [$statement['partnerName'], 'OUTSTANDING_LOAN_PAYABLE', '', '', IndianFormat::amount($statement['loanPayable'])];
                $rows[] = [$statement['partnerName'], 'OUTSTANDING_LOAN_RECEIVABLE', '', '', IndianFormat::amount($statement['loanReceivable'])];
            }

            return CsvReport::response(
                CsvReport::filename('partner-statements', $from, $to),
                ['Partner', 'Category', 'Inflow (₹)', 'Outflow (₹)', 'Net (₹)'],
                $rows
            );
        }

        return response()->json([
            'success' => true,
            'data' => $report,
            'period' => ['from' => $from, 'to' => $to],
            'financialYear' => IndianFormat::financialYear($to ?? $from ?? null),
        ]);
    }

    public function customers(Request $request): JsonResponse|StreamedResponse
    {
        $data = $this->validate($request, $this->periodRules());
        [$from, $to] = $this->resolvePeriod($data);
        $report = $this->reports->customerSummaries($from, $to);

        if ($this->wantsCsv($data)) {
            $rows = array_map(static fn (array $row): array => [
                $row['customerName'],
                $row['customerPhone'],
                (string) $row['orderCount'],
                IndianFormat::amount($row['recognizedRevenue']),
            ], $report);

            return CsvReport::response(
                CsvReport::filename('customer-wise-summary', $from, $to),
                ['Customer', 'Phone', 'Order Count', 'Recognized Revenue (₹)'],
                $rows
            );
        }

        return response()->json([
            'success' => true,
            'data' => $report,
            'period' => ['from' => $from, 'to' => $to],
            'financialYear' => IndianFormat::financialYear($to ?? $from ?? null),
        ]);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validate(Request $request, array $rules): array
    {
        return $request->validate($rules);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function periodRules(): array
    {
        return [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'financial_year' => ['nullable', 'regex:/^\d{4}(?:-\d{2})?$/', 'required_with:quarter'],
            'quarter' => ['nullable', 'integer', 'between:1,4'],
            'format' => ['nullable', Rule::in(['json', 'csv'])],
        ];
    }

    /**
     * An April–March FY (optionally narrowed to an Indian quarter) takes
     * precedence over the generic from/to filters. Existing range requests are
     * untouched, so this is purely additive.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?string, 1: ?string}
     */
    private function resolvePeriod(array $data): array
    {
        if (! empty($data['financial_year'])) {
            $bounds = isset($data['quarter'])
                ? IndianFormat::quarterRange($data['financial_year'], (int) $data['quarter'])
                : IndianFormat::financialYearRange($data['financial_year']);

            return [$bounds['from'], $bounds['to']];
        }

        return [$data['from'] ?? null, $data['to'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function wantsCsv(array $data): bool
    {
        return ($data['format'] ?? 'json') === 'csv';
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function json(array $report, ?string $from, ?string $to): JsonResponse
    {
        return response()->json(array_merge(['success' => true], $report, [
            'financialYear' => IndianFormat::financialYear($to ?? $from ?? null),
        ]));
    }

    /**
     * Exports carry grouped Indian amounts; JSON keeps machine-readable values.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<int, mixed>>
     */
    private function lineRows(array $lines): array
    {
        return array_map(static fn (array $line): array => [
            $line['section'],
            $line['lineItem'],
            IndianFormat::amount($line['amount']),
        ], $lines);
    }
}
