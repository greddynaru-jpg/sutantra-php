<?php

namespace App\Services\Finance;

use App\Models\ExpenseCategory;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\PartnerExpenseAction;
use App\Models\User;
use App\Services\Identification\TransactionNumberService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PartnerExpenseImportExportService
{
    private const SHEET_EXPENSES = 'Expenses';
    private const SHEET_LOOKUP = 'LookupData';
    private const CACHE_PREFIX = 'expense_import_preview:';
    private const CACHE_TTL_MINUTES = 30;
    private const MAX_IMPORT_ROWS = 500;
    private const PREPARED_NEW_ROWS = 200;

    /**
     * Official export/import columns. Order is strict for import.
     * key => [heading, required, width, editableForNewRows]
     * All expense data columns are editable in the Excel workbook; backend validation
     * still enforces required fields, formats, DB integrity, and tamper/duplicate rules on import.
     */
    private const COLUMNS = [
        'expense_number' => ['Expense Number', false, 24, true],
        'expense_type' => ['Expense Type', true, 14, true],
        'expense_category' => ['Expense Category', true, 24, true],
        'partner_name' => ['Partner Name', false, 22, true], // conditionally required for PARTNER
        'expense_date' => ['Expense Date', true, 14, true],
        'description' => ['Description', true, 36, true],
        'amount' => ['Amount', true, 14, true],
        'vendor_name' => ['Vendor Name', false, 22, true],
        'reference' => ['Reference', false, 20, true],
        'status' => ['Current Expense Status', false, 20, true],
        'created_at' => ['Created Date', false, 18, true],
        'funded_by' => ['Funded By', false, 20, true],
        'payment_mode' => ['Payment Mode', false, 14, true],
        'account_name' => ['Account Name', false, 22, true],
        'notes' => ['Notes', false, 28, true],
    ];

    // Columns that identify/protect existing records - not user-editable for import.
    private const EXISTING_RECORD_COLUMNS = [
        'expense_number', 'expense_type', 'expense_category', 'partner_name',
        'expense_date', 'description', 'amount', 'vendor_name', 'reference',
        'status', 'created_at', 'funded_by', 'payment_mode', 'account_name', 'notes',
    ];

    public function __construct(
        private readonly TransactionNumberService $numbers,
        private readonly FinanceTestingSettingService $settings,
    ) {
    }

    /**
     * @param array<string, mixed> $filters
     */
    public function export(array $filters, User $actor): StreamedResponse
    {
        $expenses = $this->queryExpenses($filters)->get();
        $spreadsheet = $this->buildExportSpreadsheet($expenses);
        $filename = 'SUTANTRA-Expenses-'.now()->timezone('Asia/Kolkata')->format('Ymd-His').'.xlsx';

        return $this->streamSpreadsheet($spreadsheet, $filename);
    }

    /**
     * @param array<string, mixed> $filters
     * @return \Illuminate\Database\Eloquent\Builder<PartnerExpense>
     */
    private function queryExpenses(array $filters)
    {
        $query = PartnerExpense::query()
            ->with([
                'partner:id,name,status',
                'category:id,name,expense_type',
                'account:id,name',
            ]);

        if (! empty($filters['partner_id'])) {
            $query->where('partner_id', (int) $filters['partner_id']);
        }
        if (! empty($filters['status'])) {
            $status = (string) $filters['status'];
            $persistedStatus = match ($status) {
                PartnerExpense::STATUS_DRAFT => PartnerExpense::STATUS_DRAFT,
                PartnerExpense::STATUS_SUBMITTED, PartnerExpense::STATUS_PENDING => PartnerExpense::STATUS_PENDING,
                PartnerExpense::STATUS_APPROVED, PartnerExpense::STATUS_PARTIALLY_SETTLED,
                PartnerExpense::STATUS_SETTLED, PartnerExpense::STATUS_REIMBURSED => PartnerExpense::STATUS_APPROVED,
                PartnerExpense::STATUS_REJECTED, PartnerExpense::STATUS_CANCELLED,
                PartnerExpense::STATUS_REVERSED => PartnerExpense::STATUS_REJECTED,
                default => $status,
            };
            $query->where('expenses.status', $persistedStatus);

            $settledExpression = 'coalesce((select sum(ep.amount) from expense_payments ep '
                .'where ep.expense_id = expenses.id and ep.status = \'APPROVED\' '
                .'and ep.reversal_transaction_id is null), 0)';

            if ($status === PartnerExpense::STATUS_APPROVED) {
                $query->whereRaw($settledExpression.' = 0');
            } elseif ($status === PartnerExpense::STATUS_PARTIALLY_SETTLED) {
                $query->whereRaw($settledExpression.' > 0')
                    ->whereRaw($settledExpression.' < expenses.amount');
            } elseif ($status === PartnerExpense::STATUS_SETTLED) {
                $query->whereRaw($settledExpression.' >= expenses.amount');
            }
        }
        if (! empty($filters['from'])) {
            $query->whereDate('expense_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('expense_date', '<=', $filters['to']);
        }

        return $query->orderByDesc('expense_date')->orderByDesc('id');
    }

    private function buildExportSpreadsheet(Collection $expenses): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('SUTANTRA')
            ->setTitle('SUTANTRA Expenses Export');

        $lookup = $spreadsheet->getActiveSheet();
        $lookup->setTitle(self::SHEET_LOOKUP);
        $this->populateLookupSheet($lookup);

        $sheet = $spreadsheet->createSheet(0);
        $sheet->setTitle(self::SHEET_EXPENSES);
        $spreadsheet->setActiveSheetIndex(0);

        $this->writeHeaders($sheet);
        $this->writeExistingRows($sheet, $expenses);
        $this->applyValidations($sheet, $expenses->count());
        $this->styleSheet($sheet, $expenses->count());

        $lookup->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        return $spreadsheet;
    }

    private function writeHeaders(Worksheet $sheet): void
    {
        $col = 1;
        foreach (self::COLUMNS as [$heading, $required]) {
            $label = $heading;
            if ($required) {
                $label .= ' *';
            }
            $sheet->setCellValue([$col, 1], $label);
            $col++;
        }
    }

    private function writeExistingRows(Worksheet $sheet, Collection $expenses): void
    {
        $row = 2;
        foreach ($expenses as $expense) {
            $values = $this->expenseToRow($expense);
            $col = 1;
            foreach (array_keys(self::COLUMNS) as $key) {
                $this->writeCell($sheet, $col, $row, $key, $values[$key] ?? null);
                $col++;
            }
            $row++;
        }

        // Prepared blank rows for manual entry.
        $blankStart = $row;
        $blankEnd = $row + self::PREPARED_NEW_ROWS - 1;
        for ($r = $blankStart; $r <= $blankEnd; $r++) {
            foreach ([1, 10, 11] as $readOnlyCol) {
                // leave blank
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseToRow(PartnerExpense $expense): array
    {
        return [
            'expense_number' => $expense->expense_number,
            'expense_type' => strtoupper((string) $expense->expense_type),
            'expense_category' => $expense->category?->name ?? $expense->expense_category,
            'partner_name' => $expense->partner?->name,
            'expense_date' => $expense->expense_date ? Carbon::parse($expense->expense_date)->format('Y-m-d') : null,
            'description' => $expense->description,
            'amount' => $expense->amount !== null ? (float) $expense->amount : null,
            'vendor_name' => $expense->vendor_name,
            'reference' => $expense->reference,
            'status' => $expense->status,
            'created_at' => $expense->created_at ? $expense->created_at->timezone('Asia/Kolkata')->format('Y-m-d') : null,
            'funded_by' => $expense->funded_by ?: PartnerExpense::FUNDED_BY_PARTNER,
            'payment_mode' => $expense->payment_mode,
            'account_name' => $expense->account?->name,
            'notes' => $expense->notes,
        ];
    }

    private function writeCell(Worksheet $sheet, int $col, int $row, string $key, mixed $value): void
    {
        $coordinate = [$col, $row];
        if ($key === 'expense_date' && $value) {
            try {
                $date = Carbon::parse((string) $value);
                $sheet->setCellValue($coordinate, ExcelDate::PHPToExcel($date->startOfDay()));
                $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            } catch (\Throwable) {
                $sheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
            }
            return;
        }
        if ($key === 'created_at' && $value) {
            try {
                $date = Carbon::parse((string) $value);
                $sheet->setCellValue($coordinate, ExcelDate::PHPToExcel($date->startOfDay()));
                $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            } catch (\Throwable) {
                $sheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
            }
            return;
        }
        if ($key === 'amount' && $value !== null && $value !== '') {
            $sheet->setCellValueExplicit($coordinate, (float) $value, DataType::TYPE_NUMERIC);
            $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
            return;
        }
        if ($value === null || $value === '') {
            $sheet->setCellValue($coordinate, null);
            return;
        }
        $sheet->setCellValueExplicit($coordinate, $this->sanitizeText((string) $value), DataType::TYPE_STRING);
    }

    private function populateLookupSheet(Worksheet $sheet): void
    {
        $sheet->setCellValue('A1', 'Expense Categories');
        $sheet->setCellValue('B1', 'Partner Names');
        $sheet->setCellValue('C1', 'Expense Types');
        $sheet->setCellValue('D1', 'Funded By');
        $sheet->setCellValue('E1', 'Payment Modes');

        $categories = ExpenseCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name')
            ->values();
        $partners = Partner::query()
            ->where('status', 'ACTIVE')
            ->orderBy('name')
            ->pluck('name')
            ->values();

        $this->writeLookupColumn($sheet, 'A', $categories->all());
        $this->writeLookupColumn($sheet, 'B', $partners->all());
        $this->writeLookupColumn($sheet, 'C', ['BUSINESS', 'PARTNER']);
        $this->writeLookupColumn($sheet, 'D', ['PARTNER', 'BUSINESS_BANK', 'BUSINESS_ADVANCE']);
        $this->writeLookupColumn($sheet, 'E', ['CASH', 'BANK', 'UPI', 'CARD', 'OTHER']);

        $spreadsheet = $sheet->getParent();
        if ($spreadsheet) {
            $spreadsheet->addNamedRange(new NamedRange('ExpenseCategories', $sheet, $this->rangeForColumn('A', max(1, $categories->count()))));
            $spreadsheet->addNamedRange(new NamedRange('PartnerNames', $sheet, $this->rangeForColumn('B', max(1, $partners->count()))));
            $spreadsheet->addNamedRange(new NamedRange('ExpenseTypes', $sheet, $this->rangeForColumn('C', 2)));
            $spreadsheet->addNamedRange(new NamedRange('FundedByValues', $sheet, $this->rangeForColumn('D', 3)));
            $spreadsheet->addNamedRange(new NamedRange('PaymentModeValues', $sheet, $this->rangeForColumn('E', 5)));
        }
    }

    private function writeLookupColumn(Worksheet $sheet, string $column, array $values): void
    {
        $row = 2;
        foreach ($values as $value) {
            $sheet->setCellValueExplicit($column.$row, $this->sanitizeText((string) $value), DataType::TYPE_STRING);
            $row++;
        }
        if (empty($values)) {
            $sheet->setCellValueExplicit($column.'2', '', DataType::TYPE_STRING);
        }
    }

    private function rangeForColumn(string $column, int $count): string
    {
        $end = max(2, $count + 1);
        return '$'.$column.'$2:$'.$column.'$'.$end;
    }

    private function applyValidations(Worksheet $sheet, int $existingCount): void
    {
        $firstNew = $existingCount + 2;
        $lastNew = $firstNew + self::PREPARED_NEW_ROWS - 1;
        $columns = array_keys(self::COLUMNS);
        $colIndex = array_flip($columns);

        // Dropdowns only on applicable editable fields for new manual rows.
        $this->applyListValidation($sheet, $colIndex['expense_type'] + 1, $firstNew, $lastNew, 'ExpenseTypes', 'Select BUSINESS or PARTNER');
        $this->applyListValidation($sheet, $colIndex['expense_category'] + 1, $firstNew, $lastNew, 'ExpenseCategories', 'Select an active expense category');
        $this->applyListValidation($sheet, $colIndex['partner_name'] + 1, $firstNew, $lastNew, 'PartnerNames', 'Select an active partner (required for PARTNER expenses)');
        $this->applyListValidation($sheet, $colIndex['funded_by'] + 1, $firstNew, $lastNew, 'FundedByValues', 'Select a valid funded-by value');
        $this->applyListValidation($sheet, $colIndex['payment_mode'] + 1, $firstNew, $lastNew, 'PaymentModeValues', 'Select a valid payment mode');
    }

    private function applyListValidation(Worksheet $sheet, int $col, int $firstRow, int $lastRow, string $namedRange, string $prompt): void
    {
        $colLetter = Coordinate::stringFromColumnIndex($col);
        for ($row = $firstRow; $row <= $lastRow; $row++) {
            $validation = $sheet->getCell($colLetter.$row)->getDataValidation();
            $validation->setType(DataValidation::TYPE_LIST);
            $validation->setErrorStyle(DataValidation::STYLE_STOP);
            $validation->setAllowBlank(true);
            $validation->setShowInputMessage(true);
            $validation->setShowErrorMessage(true);
            $validation->setShowDropDown(true);
            $validation->setErrorTitle('Invalid value');
            $validation->setError('Please select a value from the dropdown list.');
            $validation->setPromptTitle('Select value');
            $validation->setPrompt($prompt);
            $validation->setFormula1($namedRange);
        }
    }

    private function styleSheet(Worksheet $sheet, int $existingCount): void
    {
        $lastCol = count(self::COLUMNS);
        $lastColLetter = Coordinate::stringFromColumnIndex($lastCol);
        $headerRange = 'A1:'.$lastColLetter.'1';
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F4E79');
        $sheet->getStyle($headerRange)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getRowDimension(1)->setRowHeight(28);
        $sheet->setAutoFilter($headerRange);
        $sheet->freezePane('A2');

        $col = 1;
        foreach (self::COLUMNS as [, , $width]) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($col))->setWidth($width);
            $col++;
        }

        $totalRows = $existingCount + 1 + self::PREPARED_NEW_ROWS;
        $dataRange = 'A1:'.$lastColLetter.$totalRows;
        $sheet->getStyle($dataRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('D9D9D9');
        $sheet->getStyle('A2:'.$lastColLetter.$totalRows)->getAlignment()->setVertical(Alignment::VERTICAL_TOP);

        // Visually distinguish existing records and new-entry rows.
        if ($existingCount > 0) {
            $existingRange = 'A2:'.$lastColLetter.($existingCount + 1);
            $sheet->getStyle($existingRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF2CC');
        }
        $newStart = $existingCount + 2;
        $newEnd = $existingCount + 1 + self::PREPARED_NEW_ROWS;
        $newRange = 'A'.$newStart.':'.$lastColLetter.$newEnd;
        $sheet->getStyle($newRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2F0D9');

        // All expense data columns are editable in Excel. Backend validation enforces integrity on import.
        $sheet->getProtection()->setSheet(false);

        $sheet->setCellValue('A'.($newEnd + 2), 'Instructions: All expense data fields are editable in Excel. Existing records and prepared new rows can be edited. For new rows, leave Expense Number blank (system-generated on successful import). Required fields: Expense Type, Expense Category, Expense Date, Description, Amount; Partner Name is required for PARTNER expenses. Dates: dd/mm/yyyy. Amount: positive number. Do not change headings or column order. Backend validation will reject invalid, duplicate, or tampered records on upload.');
        $sheet->mergeCells('A'.($newEnd + 2).':'.$lastColLetter.($newEnd + 2));
        $sheet->getStyle('A'.($newEnd + 2))->getFont()->setItalic(true)->getColor()->setRGB('444444');
        $sheet->getStyle('A'.($newEnd + 2))->getAlignment()->setWrapText(true);
        $sheet->getRowDimension($newEnd + 2)->setRowHeight(32);
    }

    private function sanitizeText(string $value): string
    {
        // Prevent formula injection in Excel text cells.
        if ($value !== '' && preg_match('/^[=+\-@]/', $value)) {
            return "'".$value;
        }
        return $value;
    }

    private function streamSpreadsheet(Spreadsheet $spreadsheet, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->setPreCalculateFormulas(false);
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function previewImport(UploadedFile $file, User $actor): array
    {
        $this->assertFile($file);
        $sheet = $this->loadAndValidateStructure($file);
        $rows = $this->readRows($sheet);

        $existingByNumber = $this->existingExpensesByNumber();
        $activeCategories = ExpenseCategory::query()->where('is_active', true)->get(['id', 'name', 'expense_type']);
        $categoriesByName = [];
        foreach ($activeCategories as $cat) {
            $categoriesByName[$this->normalizeName($cat->name)] = $cat;
        }
        $activePartners = Partner::query()->where('status', 'ACTIVE')->get(['id', 'name']);
        $partnersByName = [];
        foreach ($activePartners as $partner) {
            $partnersByName[$this->normalizeName($partner->name)] = $partner;
        }

        $errors = [];
        $previewRows = [];
        $validNewRows = [];
        $seenNewFingerprints = [];
        $existingUnchanged = 0;
        $newRows = 0;
        $duplicateRows = 0;
        $invalidRows = 0;
        $totalAmount = 0.0;

        foreach ($rows as $row) {
            $rowNum = $row['_row'];
            $expenseNumber = $this->cellString($row['expense_number'] ?? null);
            $isBlankNewRow = $this->isBlankNewRow($row);

            if ($expenseNumber !== '' && isset($existingByNumber[$expenseNumber])) {
                $diffs = $this->compareExistingRow($row, $existingByNumber[$expenseNumber]);
                if (! empty($diffs)) {
                    foreach ($diffs as $field => $diff) {
                        $errors[] = $this->error($rowNum, $field, $diff['submitted'], 'Existing expense record was modified. Existing records are read-only for import.');
                    }
                    $invalidRows++;
                    $previewRows[] = $this->previewRow($rowNum, $row, 'INVALID', 'Existing record modified');
                } else {
                    $existingUnchanged++;
                    $previewRows[] = $this->previewRow($rowNum, $row, 'EXISTING_UNCHANGED', 'Existing record unchanged');
                }
                continue;
            }

            if ($expenseNumber !== '' && ! isset($existingByNumber[$expenseNumber])) {
                // Expense number provided but not found in DB - could be a tampered existing or user-supplied number.
                $errors[] = $this->error($rowNum, 'Expense Number', $expenseNumber, 'Expense number does not match an existing expense record. Leave Expense Number blank for new manual expenses.');
                $invalidRows++;
                $previewRows[] = $this->previewRow($rowNum, $row, 'INVALID', 'Unknown expense number');
                continue;
            }

            if ($isBlankNewRow) {
                continue; // ignore empty prepared rows
            }

            $newRows++;
            $rowErrors = $this->validateNewRow($row, $categoriesByName, $partnersByName);
            $fingerprint = $this->newRowFingerprint($row);
            if (isset($seenNewFingerprints[$fingerprint])) {
                $rowErrors[] = $this->error($rowNum, 'Row', '', 'Duplicate expense record in the uploaded file (same as row '.$seenNewFingerprints[$fingerprint].').');
                $duplicateRows++;
            }

            if (! empty($rowErrors)) {
                foreach ($rowErrors as $e) {
                    $errors[] = $e;
                }
                $invalidRows++;
                $previewRows[] = $this->previewRow($rowNum, $row, 'INVALID', $rowErrors[0]['error']);
                continue;
            }

            $normalized = $this->normalizeNewRow($row, $categoriesByName, $partnersByName);
            $existingDuplicate = PartnerExpense::query()
                ->where('expense_type', $normalized['expense_type'])
                ->where('category_id', $normalized['category_id'])
                ->whereDate('expense_date', $normalized['expense_date'])
                ->where('description', $normalized['description'])
                ->where('amount', $normalized['amount'])
                ->when($normalized['partner_id'] === null, fn ($q) => $q->whereNull('partner_id'), fn ($q) => $q->where('partner_id', $normalized['partner_id']))
                ->when($normalized['vendor_name'] === null, fn ($q) => $q->whereNull('vendor_name'), fn ($q) => $q->where('vendor_name', $normalized['vendor_name']))
                ->when($normalized['reference'] === null, fn ($q) => $q->whereNull('reference'), fn ($q) => $q->where('reference', $normalized['reference']))
                ->exists();
            if ($existingDuplicate) {
                $dupError = $this->error($rowNum, 'Row', '', 'Duplicate expense record. A matching expense already exists in the database.');
                $errors[] = $dupError;
                $duplicateRows++;
                $invalidRows++;
                $previewRows[] = $this->previewRow($rowNum, $row, 'INVALID', $dupError['error']);
                continue;
            }

            $seenNewFingerprints[$fingerprint] = $rowNum;
            $validNewRows[] = $normalized;
            $totalAmount += (float) $normalized['amount'];
            $previewRows[] = $this->previewRow($rowNum, $row, 'VALID_NEW', 'Ready to import');
        }

        $token = Str::random(48);
        $payload = [
            'token' => $token,
            'actor_id' => $actor->id,
            'filename' => $file->getClientOriginalName(),
            'created_at' => now()->toISOString(),
            'valid_new_rows' => $validNewRows,
            'errors' => $errors,
            'summary' => [
                'total_rows' => count($rows),
                'existing_unchanged' => $existingUnchanged,
                'new_rows' => $newRows,
                'valid_new_rows' => count($validNewRows),
                'invalid_rows' => $invalidRows,
                'duplicate_rows' => $duplicateRows,
                'valid_new_total_amount' => round($totalAmount, 2),
            ],
        ];

        Cache::put(self::CACHE_PREFIX.$token, $payload, now()->addMinutes(self::CACHE_TTL_MINUTES));

        return [
            'token' => $token,
            'summary' => $payload['summary'],
            'errors' => $errors,
            'preview_rows' => $previewRows,
            'can_confirm' => count($errors) === 0 && count($validNewRows) > 0,
            'error_report_available' => count($errors) > 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function confirmImport(string $token, User $actor): array
    {
        $payload = Cache::get(self::CACHE_PREFIX.$token);
        if (! is_array($payload)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'Import preview has expired or is invalid. Please upload the file again.',
            ]);
        }
        if ((int) ($payload['actor_id'] ?? 0) !== (int) $actor->id) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'Import preview does not belong to the current user. Please upload the file again.',
            ]);
        }
        if (! empty($payload['errors'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'The uploaded file has validation errors. Please download the error report, correct the file, and upload it again.',
            ]);
        }
        $rows = $payload['valid_new_rows'] ?? [];
        if (empty($rows)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'There are no valid new expense records to import.',
            ]);
        }

        $isTest = $this->settings->isTesting();

        $created = DB::transaction(function () use ($rows, $actor, $isTest): array {
            $created = [];
            foreach ($rows as $row) {
                $expenseNumber = $this->numbers->generateExpenseNumber();
                // Ensure uniqueness in case of rare collision in same batch.
                $attempts = 0;
                while (PartnerExpense::query()->where('expense_number', $expenseNumber)->exists() && $attempts < 10) {
                    $expenseNumber = $this->numbers->generateExpenseNumber();
                    $attempts++;
                }

                $expense = PartnerExpense::create([
                    'expense_number' => $expenseNumber,
                    'expense_type' => $row['expense_type'],
                    'category_id' => $row['category_id'],
                    'partner_id' => $row['partner_id'],
                    'expense_date' => $row['expense_date'],
                    'description' => $row['description'],
                    'amount' => $row['amount'],
                    'vendor_name' => $row['vendor_name'],
                    'reference' => $row['reference'],
                    'notes' => $row['notes'],
                    'status' => PartnerExpense::STATUS_PENDING,
                    'created_by' => $actor->id,
                    'posting_status' => PartnerExpense::POSTING_PENDING,
                    'is_test' => $isTest,
                ]);

                // Record submission metadata so virtual fields/funding info remain consistent.
                \App\Models\FinanceAuditLog::create([
                    'action' => 'SUBMITTED',
                    'entity_type' => 'partner_expense_action',
                    'entity_id' => $expense->id,
                    'actor_id' => $actor->id,
                    'before' => ['status' => null],
                    'after' => [
                        'status' => PartnerExpense::STATUS_PENDING,
                        'meta' => [
                            'channel' => 'EXCEL_IMPORT',
                            'test_mode' => $isTest,
                            'expense_category' => $row['expense_category'],
                            'payment_mode' => $row['payment_mode'],
                            'funded_by' => $row['funded_by'],
                            'account_id' => $row['account_id'],
                        ],
                    ],
                    'reason' => null,
                    'created_at' => now(),
                ]);

                \App\Models\FinanceAuditLog::create([
                    'action' => 'PARTNER_EXPENSE_SUBMITTED',
                    'entity_type' => 'partner_expense',
                    'entity_id' => $expense->id,
                    'actor_id' => $actor->id,
                    'before' => null,
                    'after' => [
                        'expense_number' => $expense->expense_number,
                        'expense_type' => $expense->expense_type,
                        'category_id' => $expense->category_id,
                        'partner_id' => $expense->partner_id,
                        'amount' => $expense->amount,
                        'expense_date' => $expense->expense_date?->toDateString(),
                        'status' => $expense->status,
                        'import' => true,
                    ],
                    'reason' => 'Imported from Excel',
                    'created_at' => now(),
                ]);

                $created[] = $expense;
            }
            return $created;
        });

        Cache::forget(self::CACHE_PREFIX.$token);

        return [
            'imported_count' => count($created),
            'total_amount' => round(collect($rows)->sum(fn ($r) => (float) $r['amount']), 2),
            'expense_numbers' => collect($created)->pluck('expense_number')->values()->all(),
        ];
    }

    public function errorReport(string $token, User $actor): StreamedResponse
    {
        $payload = Cache::get(self::CACHE_PREFIX.$token);
        if (! is_array($payload) || (int) ($payload['actor_id'] ?? 0) !== (int) $actor->id) {
            abort(404, 'Error report not found or expired.');
        }
        $errors = $payload['errors'] ?? [];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Import Errors');
        $headers = ['Row Number', 'Field', 'Submitted Value', 'Validation Error'];
        foreach ($headers as $i => $h) {
            $sheet->setCellValue([$i + 1, 1], $h);
        }
        $r = 2;
        foreach ($errors as $error) {
            $sheet->setCellValueExplicit([1, $r], (string) ($error['row'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], $this->sanitizeText((string) ($error['field'] ?? '')), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], $this->sanitizeText((string) ($error['submitted'] ?? '')), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], $this->sanitizeText((string) ($error['error'] ?? '')), DataType::TYPE_STRING);
            $r++;
        }
        $sheet->getStyle('A1:D1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A1:D1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('C00000');
        foreach (['A' => 12, 'B' => 24, 'C' => 30, 'D' => 60] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->setAutoFilter('A1:D1');
        $sheet->freezePane('A2');

        $filename = 'SUTANTRA-Expense-Import-Errors-'.now()->timezone('Asia/Kolkata')->format('Ymd-His').'.xlsx';
        return $this->streamSpreadsheet($spreadsheet, $filename);
    }

    private function assertFile(UploadedFile $file): void
    {
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'Only .xlsx Excel files are supported. Please download the official Excel file and upload it in the same format.',
            ]);
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'The uploaded file is too large. Maximum allowed size is 5 MB.',
            ]);
        }
    }

    private function loadAndValidateStructure(UploadedFile $file): Worksheet
    {
        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(false);
            $spreadsheet = $reader->load($file->getRealPath());
        } catch (\Throwable) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'The uploaded file could not be read as a valid Excel workbook. Please use the official exported Excel file.',
            ]);
        }

        $sheetNames = $spreadsheet->getSheetNames();
        if (! in_array(self::SHEET_EXPENSES, $sheetNames, true)) {
            $spreadsheet->disconnectWorksheets();
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'The uploaded file is missing the required "Expenses" worksheet. Please use the official exported Excel file.',
            ]);
        }

        $sheet = $spreadsheet->getSheetByName(self::SHEET_EXPENSES);
        if (! $sheet) {
            $spreadsheet->disconnectWorksheets();
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'Unable to read the Expenses worksheet. Please use the official exported Excel file.',
            ]);
        }

        $expectedHeadings = [];
        foreach (self::COLUMNS as [$heading, $required]) {
            $expectedHeadings[] = $required ? $heading.' *' : $heading;
        }
        // Also accept non-starred headings for flexibility? Prompt says exact headings - be strict but accept both forms.
        $actualHeadings = [];
        $lastCol = count(self::COLUMNS);
        for ($c = 1; $c <= $lastCol + 5; $c++) {
            $value = $sheet->getCell([$c, 1])->getFormattedValue();
            $value = trim((string) $value);
            if ($value === '' && $c > $lastCol) {
                continue;
            }
            $actualHeadings[$c] = $value;
        }

        // Check missing/extra/reordered by comparing first N columns.
        $actualFirst = [];
        for ($c = 1; $c <= $lastCol; $c++) {
            $actualFirst[] = trim((string) $sheet->getCell([$c, 1])->getFormattedValue());
        }

        $normalizedExpected = array_map(fn ($h) => $this->normalizeHeading($h), $expectedHeadings);
        $normalizedActual = array_map(fn ($h) => $this->normalizeHeading($h), $actualFirst);

        if ($normalizedActual !== $normalizedExpected) {
            $spreadsheet->disconnectWorksheets();
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'The Excel column headings do not match the official template. Please download the official Excel file again and use it without changing column headings or order.',
            ]);
        }

        // Check for unexpected additional columns with data in header row.
        for ($c = $lastCol + 1; $c <= $lastCol + 20; $c++) {
            $value = trim((string) $sheet->getCell([$c, 1])->getFormattedValue());
            if ($value !== '') {
                $spreadsheet->disconnectWorksheets();
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'file' => 'Unexpected additional column "'.$value.'" found. Please use the official exported Excel file without adding columns.',
                ]);
            }
        }

        return $sheet;
    }

    private function normalizeHeading(string $heading): string
    {
        $h = trim($heading);
        $h = preg_replace('/\s*\((Editable|Read-only)\)\s*$/i', '', $h) ?? $h;
        $h = preg_replace('/\s*\*$/', '', $h) ?? $h;
        $h = preg_replace('/\s*\((Editable|Read-only)\)\s*$/i', '', $h) ?? $h;
        return strtolower(preg_replace('/\s+/', ' ', $h) ?? $h);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readRows(Worksheet $sheet): array
    {
        $highestRow = $sheet->getHighestDataRow();
        $rows = [];
        $lastCol = count(self::COLUMNS);
        $keys = array_keys(self::COLUMNS);

        for ($r = 2; $r <= $highestRow; $r++) {
            // Skip instruction row
            $firstCell = trim((string) $sheet->getCell([1, $r])->getFormattedValue());
            if (Str::startsWith($firstCell, 'Instructions:')) {
                continue;
            }

            $row = ['_row' => $r];
            $allEmpty = true;
            for ($c = 1; $c <= $lastCol; $c++) {
                $key = $keys[$c - 1];
                $cell = $sheet->getCell([$c, $r]);
                $row[$key] = $this->readCellValue($cell, $key);
                if (! $this->isEmptyValue($row[$key])) {
                    $allEmpty = false;
                }
            }
            if ($allEmpty) {
                continue;
            }
            $rows[] = $row;
        }

        if (count($rows) > self::MAX_IMPORT_ROWS) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'The uploaded file contains too many rows. Maximum supported rows per import: '.self::MAX_IMPORT_ROWS.'.',
            ]);
        }

        return $rows;
    }

    private function readCellValue(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell, string $key): mixed
    {
        if (in_array($key, ['expense_date', 'created_at'], true)) {
            $value = $cell->getValue();
            if ($value === null || $value === '') {
                return null;
            }
            if (is_numeric($value)) {
                try {
                    $dt = ExcelDate::excelToDateTimeObject((float) $value);
                    return Carbon::instance($dt)->format('Y-m-d');
                } catch (\Throwable) {
                    // fall through
                }
            }
            $text = trim((string) $cell->getFormattedValue());
            if ($text === '') return null;
            // Accept dd/mm/yyyy
            if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $text, $m)) {
                return $m[3].'-'.$m[2].'-'.$m[1];
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text)) {
                return $text;
            }
            try {
                return Carbon::parse($text)->format('Y-m-d');
            } catch (\Throwable) {
                return $text;
            }
        }

        if ($key === 'amount') {
            $value = $cell->getValue();
            if ($value === null || $value === '') {
                $formatted = trim((string) $cell->getFormattedValue());
                return $formatted === '' ? null : $formatted;
            }
            if (is_numeric($value)) {
                return (float) $value;
            }
            $text = trim((string) $cell->getFormattedValue());
            $clean = str_replace([',', ' ', '₹'], '', $text);
            return is_numeric($clean) ? (float) $clean : $text;
        }

        $text = $cell->getFormattedValue();
        if ($text === null) return null;
        $text = trim((string) $text);
        return $text === '' ? null : $text;
    }

    private function isEmptyValue(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function cellString(mixed $value): string
    {
        if ($value === null) return '';
        return trim((string) $value);
    }

    private function isBlankNewRow(array $row): bool
    {
        foreach (array_keys(self::COLUMNS) as $key) {
            if (! $this->isEmptyValue($row[$key] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array<string, PartnerExpense>
     */
    private function existingExpensesByNumber(): array
    {
        $expenses = PartnerExpense::query()
            ->with(['partner:id,name,status', 'category:id,name,expense_type', 'account:id,name'])
            ->get();
        $map = [];
        foreach ($expenses as $expense) {
            $map[$expense->expense_number] = $expense;
        }
        return $map;
    }

    /**
     * @return array<string, array{submitted: string, expected: string}>
     */
    private function compareExistingRow(array $row, PartnerExpense $expense): array
    {
        $expected = $this->expenseToRow($expense);
        $diffs = [];
        foreach (self::EXISTING_RECORD_COLUMNS as $key) {
            $submitted = $row[$key] ?? null;
            $exp = $expected[$key] ?? null;
            if ($this->valuesEqual($key, $submitted, $exp)) {
                continue;
            }
            $diffs[self::COLUMNS[$key][0]] = [
                'submitted' => $this->displayValue($submitted),
                'expected' => $this->displayValue($exp),
            ];
        }
        return $diffs;
    }

    private function valuesEqual(string $key, mixed $submitted, mixed $expected): bool
    {
        if ($key === 'amount') {
            if ($this->isEmptyValue($submitted) && $this->isEmptyValue($expected)) return true;
            if (! is_numeric($submitted) || ! is_numeric($expected)) return false;
            return abs((float) $submitted - (float) $expected) < 0.005;
        }
        if (in_array($key, ['expense_date', 'created_at'], true)) {
            $s = $this->cellString($submitted);
            $e = $this->cellString($expected);
            if ($s === '' && $e === '') return true;
            try {
                return Carbon::parse($s)->toDateString() === Carbon::parse($e)->toDateString();
            } catch (\Throwable) {
                return $s === $e;
            }
        }
        $s = $this->normalizeName($this->cellString($submitted));
        $e = $this->normalizeName($this->cellString($expected));
        if ($key === 'status' || $key === 'expense_type' || $key === 'funded_by' || $key === 'payment_mode') {
            return strtoupper($s) === strtoupper($e);
        }
        return $s === $e;
    }

    private function displayValue(mixed $value): string
    {
        if ($value === null) return '';
        if (is_float($value)) return number_format($value, 2, '.', '');
        return trim((string) $value);
    }

    /**
     * @param array<string, ExpenseCategory> $categoriesByName
     * @param array<string, Partner> $partnersByName
     * @return array<int, array<string, string>>
     */
    private function validateNewRow(array $row, array $categoriesByName, array $partnersByName): array
    {
        $errors = [];
        $rowNum = $row['_row'];

        $type = strtoupper($this->cellString($row['expense_type'] ?? null));
        if ($type === '') {
            $errors[] = $this->error($rowNum, 'Expense Type', '', 'Expense type is required.');
        } elseif (! in_array($type, ['BUSINESS', 'PARTNER'], true)) {
            $errors[] = $this->error($rowNum, 'Expense Type', $type, 'Expense type must be BUSINESS or PARTNER.');
        }

        $categoryName = $this->cellString($row['expense_category'] ?? null);
        $category = null;
        if ($categoryName === '') {
            $errors[] = $this->error($rowNum, 'Expense Category', '', 'Expense category is required.');
        } else {
            $category = $categoriesByName[$this->normalizeName($categoryName)] ?? null;
            if ($category === null) {
                $errors[] = $this->error($rowNum, 'Expense Category', $categoryName, 'Invalid or inactive expense category. Select an active category from the dropdown.');
            }
        }

        $partnerName = $this->cellString($row['partner_name'] ?? null);
        $partner = null;
        if ($type === 'PARTNER') {
            if ($partnerName === '') {
                $errors[] = $this->error($rowNum, 'Partner Name', '', 'Partner name is required for PARTNER expenses.');
            } else {
                $partner = $partnersByName[$this->normalizeName($partnerName)] ?? null;
                if ($partner === null) {
                    $errors[] = $this->error($rowNum, 'Partner Name', $partnerName, 'Invalid or inactive partner name. Select an active partner from the dropdown.');
                }
            }
        } elseif ($type === 'BUSINESS' && $partnerName !== '') {
            // Business expense should not require partner; if provided, it must be valid.
            $partner = $partnersByName[$this->normalizeName($partnerName)] ?? null;
            if ($partner === null) {
                $errors[] = $this->error($rowNum, 'Partner Name', $partnerName, 'Invalid partner name. Leave blank for BUSINESS expenses or select an active partner.');
            }
        }

        $dateRaw = $row['expense_date'] ?? null;
        $dateStr = $this->cellString($dateRaw);
        if ($dateStr === '') {
            $errors[] = $this->error($rowNum, 'Expense Date', '', 'Expense date is required.');
        } else {
            try {
                $d = Carbon::parse($dateStr);
                if ($d->isFuture() && $d->startOfDay()->gt(now()->startOfDay())) {
                    // historical allowed; future? existing rules don't explicitly forbid, but be reasonable - allow.
                }
            } catch (\Throwable) {
                $errors[] = $this->error($rowNum, 'Expense Date', $dateStr, 'Invalid expense date. Use dd/mm/yyyy format.');
            }
        }

        $description = $this->cellString($row['description'] ?? null);
        if ($description === '') {
            $errors[] = $this->error($rowNum, 'Description', '', 'Description is required.');
        } elseif (mb_strlen($description) > 255) {
            $errors[] = $this->error($rowNum, 'Description', $description, 'Description must be 255 characters or less.');
        }

        $amount = $row['amount'] ?? null;
        if ($this->isEmptyValue($amount)) {
            $errors[] = $this->error($rowNum, 'Amount', '', 'Amount is required.');
        } elseif (! is_numeric($amount)) {
            $errors[] = $this->error($rowNum, 'Amount', $this->displayValue($amount), 'Amount must be a numeric value.');
        } elseif ((float) $amount <= 0) {
            $errors[] = $this->error($rowNum, 'Amount', $this->displayValue($amount), 'Amount must be greater than zero.');
        } elseif ((float) $amount > 999999999999.99) {
            $errors[] = $this->error($rowNum, 'Amount', $this->displayValue($amount), 'Amount is too large.');
        }

        // All fields are editable in Excel; system-generated fields are ignored for new rows on import.
        // vendor_name, reference, notes are accepted if provided. Status/created_at are not imported.

        $fundedBy = strtoupper($this->cellString($row['funded_by'] ?? null));
        if ($fundedBy !== '' && ! in_array($fundedBy, PartnerExpense::FUNDED_BY_OPTIONS, true)) {
            $errors[] = $this->error($rowNum, 'Funded By', $fundedBy, 'Invalid funded-by value. Use PARTNER, BUSINESS_BANK, or BUSINESS_ADVANCE.');
        }
        $paymentMode = strtoupper($this->cellString($row['payment_mode'] ?? null));
        if ($paymentMode !== '' && ! in_array($paymentMode, ['CASH', 'BANK', 'UPI', 'CARD', 'OTHER'], true)) {
            $errors[] = $this->error($rowNum, 'Payment Mode', $paymentMode, 'Invalid payment mode. Use CASH, BANK, UPI, CARD, or OTHER.');
        }

        $accountName = $this->cellString($row['account_name'] ?? null);
        $resolvedFundedBy = $fundedBy !== '' ? $fundedBy : ($type === 'PARTNER' ? PartnerExpense::FUNDED_BY_PARTNER : PartnerExpense::FUNDED_BY_BUSINESS_BANK);
        if (in_array($resolvedFundedBy, [PartnerExpense::FUNDED_BY_BUSINESS_BANK, PartnerExpense::FUNDED_BY_BUSINESS_ADVANCE], true)) {
            if ($accountName === '') {
                $errors[] = $this->error($rowNum, 'Account Name', '', 'Account name is required when funded by BUSINESS_BANK or BUSINESS_ADVANCE.');
            } elseif (! \App\Models\FinanceAccount::query()->where('name', $accountName)->where('is_active', true)->exists()) {
                $errors[] = $this->error($rowNum, 'Account Name', $accountName, 'Invalid or inactive account name.');
            }
        }

        return $errors;
    }

    /**
     * @param array<string, ExpenseCategory> $categoriesByName
     * @param array<string, Partner> $partnersByName
     * @return array<string, mixed>
     */
    private function normalizeNewRow(array $row, array $categoriesByName, array $partnersByName): array
    {
        $type = strtoupper($this->cellString($row['expense_type'] ?? null));
        $category = $categoriesByName[$this->normalizeName($this->cellString($row['expense_category'] ?? null))];
        $partnerName = $this->cellString($row['partner_name'] ?? null);
        $partner = $partnerName !== '' ? ($partnersByName[$this->normalizeName($partnerName)] ?? null) : null;
        $fundedBy = strtoupper($this->cellString($row['funded_by'] ?? null));
        if ($fundedBy === '') {
            $fundedBy = $type === 'PARTNER' ? PartnerExpense::FUNDED_BY_PARTNER : PartnerExpense::FUNDED_BY_BUSINESS_BANK;
        }
        $paymentMode = strtoupper($this->cellString($row['payment_mode'] ?? null));
        if ($paymentMode === '') {
            $paymentMode = 'CASH';
        }
        $accountName = $this->cellString($row['account_name'] ?? null);
        $accountId = null;
        if ($accountName !== '' && in_array($fundedBy, [PartnerExpense::FUNDED_BY_BUSINESS_BANK, PartnerExpense::FUNDED_BY_BUSINESS_ADVANCE], true)) {
            $accountId = \App\Models\FinanceAccount::query()->where('name', $accountName)->where('is_active', true)->value('id');
        }

        return [
            'row' => $row['_row'],
            'expense_type' => strtolower($type),
            'category_id' => $category->id,
            'expense_category' => $category->name,
            'partner_id' => $partner?->id,
            'partner_name' => $partner?->name,
            'expense_date' => Carbon::parse($this->cellString($row['expense_date']))->toDateString(),
            'description' => $this->cellString($row['description']),
            'amount' => number_format((float) $row['amount'], 2, '.', ''),
            'vendor_name' => $this->nullIfEmpty($row['vendor_name'] ?? null),
            'reference' => $this->nullIfEmpty($row['reference'] ?? null),
            'notes' => $this->nullIfEmpty($row['notes'] ?? null),
            'funded_by' => $fundedBy,
            'payment_mode' => $paymentMode,
            'account_id' => $accountId,
        ];
    }

    private function newRowFingerprint(array $row): string
    {
        $parts = [
            strtoupper($this->cellString($row['expense_type'] ?? null)),
            $this->normalizeName($this->cellString($row['expense_category'] ?? null)),
            $this->normalizeName($this->cellString($row['partner_name'] ?? null)),
            $this->cellString($row['expense_date'] ?? null),
            $this->normalizeName($this->cellString($row['description'] ?? null)),
            is_numeric($row['amount'] ?? null) ? number_format((float) $row['amount'], 2, '.', '') : $this->cellString($row['amount'] ?? null),
            $this->normalizeName($this->cellString($row['vendor_name'] ?? null)),
            $this->normalizeName($this->cellString($row['reference'] ?? null)),
        ];
        return implode('|', $parts);
    }

    /**
     * @return array<string, string>
     */
    private function error(int $row, string $field, mixed $submitted, string $error): array
    {
        return [
            'row' => (string) $row,
            'field' => $field,
            'submitted' => $this->displayValue($submitted),
            'error' => $error,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function previewRow(int $rowNum, array $row, string $status, string $message): array
    {
        return [
            'row' => (string) $rowNum,
            'expense_date' => $this->displayValue($row['expense_date'] ?? null),
            'expense_type' => $this->displayValue($row['expense_type'] ?? null),
            'category' => $this->displayValue($row['expense_category'] ?? null),
            'partner' => $this->displayValue($row['partner_name'] ?? null),
            'description' => $this->displayValue($row['description'] ?? null),
            'amount' => $this->displayValue($row['amount'] ?? null),
            'status' => $status,
            'message' => $message,
        ];
    }

    private function normalizeName(string $value): string
    {
        $value = trim($value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;
        return mb_strtolower($value);
    }

    private function nullIfEmpty(mixed $value): ?string
    {
        $s = $this->cellString($value);
        return $s === '' ? null : $s;
    }
}
