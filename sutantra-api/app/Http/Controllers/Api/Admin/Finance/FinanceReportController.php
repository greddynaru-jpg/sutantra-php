<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\FinanceTransaction;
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
        $report = $this->reports->pnl($data['from'] ?? null, $data['to'] ?? null);

        if ($this->wantsCsv($data)) {
            return CsvReport::response(
                CsvReport::filename('profit-and-loss', $data['from'] ?? null, $data['to'] ?? null),
                ['Section', 'Line Item', 'Amount'],
                $this->lineRows($report['lines'])
            );
        }

        return $this->json($report);
    }

    public function balanceSheet(Request $request): JsonResponse|StreamedResponse
    {
        $data = $this->validate($request, [
            'as_of' => ['nullable', 'date'],
            'format' => ['nullable', Rule::in(['json', 'csv'])],
        ]);
        $report = $this->reports->balanceSheet($data['as_of'] ?? null);

        if ($this->wantsCsv($data)) {
            return CsvReport::response(
                CsvReport::filename('balance-sheet', $data['as_of'] ?? null, null),
                ['Section', 'Line Item', 'Amount'],
                $this->lineRows($report['lines'])
            );
        }

        return $this->json($report);
    }

    public function cashFlow(Request $request): JsonResponse|StreamedResponse
    {
        $data = $this->validate($request, $this->periodRules());
        $report = $this->reports->cashFlow($data['from'] ?? null, $data['to'] ?? null);

        if ($this->wantsCsv($data)) {
            return CsvReport::response(
                CsvReport::filename('cash-flow', $data['from'] ?? null, $data['to'] ?? null),
                ['Section', 'Line Item', 'Amount'],
                $this->lineRows($report['lines'])
            );
        }

        return $this->json($report);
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

        $rows = $this->reports->ledgerRows($data);

        if ($this->wantsCsv($data)) {
            return CsvReport::response(
                CsvReport::filename('ledger-register', $data['from'] ?? null, $data['to'] ?? null),
                [
                    'Transaction Number', 'Date', 'Account', 'Partner', 'Category',
                    'Direction', 'Amount', 'Description', 'Recorded By', 'Is Reversal',
                ],
                array_map(static fn (array $row): array => array_values($row), $rows)
            );
        }

        return response()->json([
            'success' => true,
            'data' => $rows,
            'meta' => ['count' => count($rows)],
        ]);
    }

    public function partners(Request $request): JsonResponse|StreamedResponse
    {
        $data = $this->validate($request, $this->periodRules());
        $report = $this->reports->partnerStatements($data['from'] ?? null, $data['to'] ?? null);

        if ($this->wantsCsv($data)) {
            $rows = [];

            foreach ($report as $statement) {
                foreach ($statement['lines'] as $line) {
                    $rows[] = [
                        $statement['partnerName'],
                        $line['category'],
                        $line['inflow'],
                        $line['outflow'],
                        $line['net'],
                    ];
                }

                $rows[] = [$statement['partnerName'], 'OUTSTANDING_LOAN_PAYABLE', '', '', $statement['loanPayable']];
                $rows[] = [$statement['partnerName'], 'OUTSTANDING_LOAN_RECEIVABLE', '', '', $statement['loanReceivable']];
            }

            return CsvReport::response(
                CsvReport::filename('partner-statements', $data['from'] ?? null, $data['to'] ?? null),
                ['Partner', 'Category', 'Inflow', 'Outflow', 'Net'],
                $rows
            );
        }

        return response()->json([
            'success' => true,
            'data' => $report,
            'period' => ['from' => $data['from'] ?? null, 'to' => $data['to'] ?? null],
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
            'format' => ['nullable', Rule::in(['json', 'csv'])],
        ];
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
    private function json(array $report): JsonResponse
    {
        return response()->json(array_merge(['success' => true], $report));
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<int, mixed>>
     */
    private function lineRows(array $lines): array
    {
        return array_map(static fn (array $line): array => [
            $line['section'],
            $line['lineItem'],
            $line['amount'],
        ], $lines);
    }
}
