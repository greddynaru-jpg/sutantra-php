// use statements omitted - running inside tinker
$results = [];
function rec(&$results, $test, $expected, $actual, $pass) {
    $results[] = ['test'=>$test,'expected'=>$expected,'actual'=>$actual,'status'=>$pass?'PASS':'FAIL'];
}

\Illuminate\Support\Facades\DB::beginTransaction();
try {
    $user = User::factory()->create(['role' => 'SUPER_ADMIN', 'is_active' => true]);
    auth()->setUser($user);
    $partner = Partner::create(['name'=>'Test Partner Editable','status'=>'ACTIVE','email'=>'tpedit@example.com','phone'=>'9999900002']);
    $category = ExpenseCategory::query()->where('is_active', true)->orderBy('id')->first();
    $catName = $category->name;
    $account = \App\Models\FinanceAccount::query()->where('is_active', true)->first();
    if (!$account) {
        $account = \App\Models\FinanceAccount::create(['name'=>'Test Bank Editable','type'=>'BANK','opening_balance'=>0,'current_balance'=>0,'is_active'=>true]);
    }

    // Create an existing expense so we can test existing row is editable in Excel
    $existing = PartnerExpense::create([
        'expense_number' => 'EXP-TEST-EXISTING-001',
        'expense_type' => 'business',
        'category_id' => $category->id,
        'expense_category' => $catName,
        'expense_date' => '2026-11-01',
        'description' => 'Existing expense row',
        'amount' => 999.00,
        'vendor_name' => 'Old Vendor',
        'reference' => 'OLD-REF',
        'status' => 'PENDING',
        'funded_by' => 'BUSINESS_BANK',
        'payment_mode' => 'CASH',
        'account_id' => $account->id,
        'created_by' => $user->id,
    ]);

    $controller = app(\App\Http\Controllers\Api\Admin\Finance\PartnerExpenseController::class);

    // 1. Download
    $req = \Illuminate\Http\Request::create('/api/admin/finance/partner-expenses/export', 'GET');
    $req->setUserResolver(fn() => $user);
    app()->instance('request', $req);
    $resp = $controller->export($req);
    ob_start(); $resp->sendContent(); $xlsx = ob_get_clean();
    file_put_contents(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit.xlsx', $xlsx);
    rec($results,'Download Excel','File downloads correctly', strlen($xlsx)>1000 ? 'Downloaded '.strlen($xlsx).' bytes' : 'Failed', strlen($xlsx)>1000);

    // 2. Open and check all fields editable / no protection blocking editing
    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx');
    $spreadsheet = $reader->load(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit.xlsx');
    $sheet = $spreadsheet->getSheetByName('Expenses');
    $prot = $sheet->getProtection();
    $sheetProtected = $prot->isProtectionEnabled();
    $highestRow = $sheet->getHighestRow();

    // Find existing row and first new row
    $existingRowNum = null; $newRowNum = null;
    for ($r=2; $r<=$highestRow; $r++) {
        $a = trim((string)$sheet->getCell([1,$r])->getFormattedValue());
        $b = trim((string)$sheet->getCell([2,$r])->getFormattedValue());
        if ($a === 'EXP-TEST-EXISTING-001') $existingRowNum = $r;
        if ($a === '' && $b === '' && $newRowNum === null) $newRowNum = $r;
        if (Str::startsWith($a, 'Instructions:')) break;
    }

    // Check all data columns editable (no locked cells) for existing and new rows
    $allEditable = true; $lockedDetails = [];
    $colCount = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestColumn());
    for ($c=1; $c<=$colCount; $c++) {
        foreach ([$existingRowNum, $newRowNum] as $rn) {
            if (!$rn) continue;
            $lock = $sheet->getCell([$c,$rn])->getStyle()->getProtection()->getLocked();
            $isLocked = $lock === \PhpOffice\PhpSpreadsheet\Style\Protection::PROTECTION_PROTECTED;
            // In unprotected sheet, locked flag doesn't block; but user asked no cell-level locking preventing editing.
            // Best is unlocked or sheet not protected. We check sheet not protected and/or cells unlocked.
            if ($sheetProtected && $isLocked) { $allEditable = false; $lockedDetails[] = "r{$rn}c{$c}"; }
        }
    }
    rec($results,'All fields editable (no protection blocking)','All data columns editable in existing and new rows', 'sheetProtected='.($sheetProtected?'1':'0').', lockedBlocking='.count($lockedDetails).($lockedDetails? ' ['.implode(',',$lockedDetails).']':''), !$sheetProtected || $allEditable);

    // 3. Dropdowns
    $dvType = $sheet->getCell([2,$newRowNum])->getDataValidation();
    $dvCat = $sheet->getCell([3,$newRowNum])->getDataValidation();
    $dvPartner = $sheet->getCell([4,$newRowNum])->getDataValidation();
    $dropdownOk = $dvType->getType()===\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST
        && $dvCat->getType()===\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST
        && $dvPartner->getType()===\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST;
    rec($results,'Dropdowns','Selections work', 'type='.$dvType->getFormula1().', cat='.$dvCat->getFormula1().', partner='.$dvPartner->getFormula1(), $dropdownOk);

    // 4. Edit existing row and add new rows
    // Edit existing row (all available data columns - we'll change description/vendor/reference/amount)
    $sheet->setCellValue([6,$existingRowNum], 'Existing expense row edited');
    $sheet->setCellValue([7,$existingRowNum], 1111);
    $sheet->setCellValue([8,$existingRowNum], 'Edited Vendor');
    $sheet->setCellValue([9,$existingRowNum], 'EDITED-REF');

    // Sample BUSINESS
    $bRow = $newRowNum;
    $sheet->setCellValue([2,$bRow], 'BUSINESS');
    $sheet->setCellValue([3,$bRow], $catName);
    $sheet->setCellValue([5,$bRow], \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new DateTime('2026-11-30')));
    $sheet->getStyle([5,$bRow])->getNumberFormat()->setFormatCode('dd/mm/yyyy');
    $sheet->setCellValue([6,$bRow], 'Sample office supplies expense');
    $sheet->setCellValue([7,$bRow], 1500);
    $sheet->setCellValue([8,$bRow], 'Sample Vendor');
    $sheet->setCellValue([9,$bRow], 'TEST-BUS-001');
    $sheet->setCellValue([12,$bRow], 'BUSINESS_BANK');
    $sheet->setCellValue([13,$bRow], 'CASH');
    $sheet->setCellValue([14,$bRow], $account->name);

    // Sample PARTNER
    $pRow = $newRowNum + 1;
    $sheet->setCellValue([2,$pRow], 'PARTNER');
    $sheet->setCellValue([3,$pRow], $catName);
    $sheet->setCellValue([4,$pRow], $partner->name);
    $sheet->setCellValue([5,$pRow], \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new DateTime('2026-11-30')));
    $sheet->getStyle([5,$pRow])->getNumberFormat()->setFormatCode('dd/mm/yyyy');
    $sheet->setCellValue([6,$pRow], 'Sample partner-related expense');
    $sheet->setCellValue([7,$pRow], 2500);
    $sheet->setCellValue([9,$pRow], 'TEST-PTN-001');
    $sheet->setCellValue([12,$pRow], 'PARTNER');
    $sheet->setCellValue([13,$pRow], 'CASH');

    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->setPreCalculateFormulas(false);
    $writer->save(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_filled.xlsx');
    $spreadsheet->disconnectWorksheets();

    // 5. Reopen and confirm persisted
    $ss2 = $reader->load(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_filled.xlsx');
    $sh2 = $ss2->getSheetByName('Expenses');
    $persistExisting = trim((string)$sh2->getCell([6,$existingRowNum])->getFormattedValue());
    $persistB = trim((string)$sh2->getCell([6,$bRow])->getFormattedValue());
    $persistP = trim((string)$sh2->getCell([9,$pRow])->getFormattedValue());
    $saveOk = str_contains($persistExisting,'edited') && str_contains($persistB,'Sample office supplies expense') && $persistP==='TEST-PTN-001';
    rec($results,'Save/reopen workbook','Edited values persist', "existingDesc=$persistExisting, busDesc=$persistB, partnerRef=$persistP", $saveOk);
    $ss2->disconnectWorksheets();

    // 6. Upload through actual import endpoint - note: existing row was modified, so tamper detection should reject it (backend validation). 
    // The prompt says "existing rows must be editable in Excel" and "application reads edited values during upload" and "backend validation... enforced".
    // We'll upload and verify parser reads modified values; tamper on existing row is expected backend rejection. We'll report clearly.
    $file = new \Illuminate\Http\UploadedFile(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_filled.xlsx', 'tmp_all_edit_filled.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $uploadReq = \Illuminate\Http\Request::create('/api/admin/finance/partner-expenses/import-preview', 'POST');
    $uploadReq->files->set('file', $file);
    $uploadReq->setUserResolver(fn() => $user);
    app()->instance('request', $uploadReq);
    $previewResp = $controller->importPreview($uploadReq);
    $preview = json_decode($previewResp->getContent(), true);
    $previewOk = ($preview['success'] ?? false) === true;
    $errors = $preview['data']['errors'] ?? [];
    $summary = $preview['data']['summary'] ?? [];
    rec($results,'Upload workbook','Values read correctly', $previewOk ? 'Preview success, errors='.count($errors).', valid_new='.($summary['valid_new_rows']??0) : 'Failed: '.substr($previewResp->getContent(),0,250), $previewOk);

    // Parser read modified existing row? It should detect modification (tamper) - that means it read the values.
    $tamperDetected = collect($errors)->contains(fn($e)=>str_contains($e['error'] ?? '', 'modified') || str_contains($e['error'] ?? '', 'Existing expense record'));
    $validNew = $summary['valid_new_rows'] ?? 0;
    rec($results,'Import parser reads modified values','Modified values read; backend validation enforced', 'tamperDetected='.($tamperDetected?'1':'0').', valid_new='.$validNew.', total_errors='.count($errors), $previewOk && $tamperDetected);

    // 7. Test with clean file (no modified existing row) for valid new-row import preview
    $ss3 = $reader->load(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_filled.xlsx');
    $sh3 = $ss3->getSheetByName('Expenses');
    // revert existing row edits to original
    $sh3->setCellValue([6,$existingRowNum], 'Existing expense row');
    $sh3->setCellValue([7,$existingRowNum], 999.00);
    $sh3->setCellValue([8,$existingRowNum], 'Old Vendor');
    $sh3->setCellValue([9,$existingRowNum], 'OLD-REF');
    $w3 = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss3);
    $w3->setPreCalculateFormulas(false);
    $w3->save(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_clean.xlsx');
    $ss3->disconnectWorksheets();

    $fileClean = new \Illuminate\Http\UploadedFile(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_clean.xlsx', 'tmp_all_edit_clean.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $reqClean = \Illuminate\Http\Request::create('/api/admin/finance/partner-expenses/import-preview', 'POST');
    $reqClean->files->set('file', $fileClean);
    $reqClean->setUserResolver(fn() => $user);
    app()->instance('request', $reqClean);
    $cleanResp = $controller->importPreview($reqClean);
    $clean = json_decode($cleanResp->getContent(), true);
    $cleanSummary = $clean['data']['summary'] ?? [];
    $cleanOk = ($clean['success'] ?? false) && ($cleanSummary['valid_new_rows'] ?? 0) === 2 && ($clean['data']['can_confirm'] ?? false);
    rec($results,'Import preview (valid samples)','Correct sample rows displayed', 'valid_new='.($cleanSummary['valid_new_rows']??0).', can_confirm='.(($clean['data']['can_confirm']??false)?'1':'0').', errors='.count($clean['data']['errors']??[]), $cleanOk);

    // 8. Invalid mandatory field
    $ss4 = $reader->load(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_clean.xlsx');
    $sh4 = $ss4->getSheetByName('Expenses');
    $badRow = $newRowNum + 2;
    $sh4->setCellValue([2,$badRow], 'BUSINESS');
    $sh4->setCellValue([3,$badRow], $catName);
    // missing date, description, amount
    $w4 = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss4); $w4->setPreCalculateFormulas(false);
    $w4->save(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_bad.xlsx'); $ss4->disconnectWorksheets();
    $badFile = new \Illuminate\Http\UploadedFile(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_bad.xlsx', 'tmp_all_edit_bad.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $badReq = \Illuminate\Http\Request::create('/api/admin/finance/partner-expenses/import-preview', 'POST');
    $badReq->files->set('file', $badFile); $badReq->setUserResolver(fn() => $user); app()->instance('request', $badReq);
    $badResp = $controller->importPreview($badReq); $bad = json_decode($badResp->getContent(), true);
    $badOk = count($bad['data']['errors'] ?? []) > 0 && !($bad['data']['can_confirm'] ?? true);
    rec($results,'Invalid mandatory field rejected','Entire upload rejected', 'errors='.count($bad['data']['errors']??[]).', can_confirm='.(($bad['data']['can_confirm']??false)?'1':'0'), $badOk);

    // 9. Invalid category / invalid partner
    $ss5 = $reader->load(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_clean.xlsx');
    $sh5 = $ss5->getSheetByName('Expenses');
    $sh5->setCellValue([3,$bRow], 'NONEXISTENT_CATEGORY_XYZ');
    $sh5->setCellValue([4,$pRow], 'NONEXISTENT_PARTNER_XYZ');
    $w5 = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss5); $w5->setPreCalculateFormulas(false);
    $w5->save(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_badcat.xlsx'); $ss5->disconnectWorksheets();
    $badCatFile = new \Illuminate\Http\UploadedFile(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_badcat.xlsx', 'tmp_all_edit_badcat.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $badCatReq = \Illuminate\Http\Request::create('/api/admin/finance/partner-expenses/import-preview', 'POST');
    $badCatReq->files->set('file', $badCatFile); $badCatReq->setUserResolver(fn() => $user); app()->instance('request', $badCatReq);
    $badCatResp = $controller->importPreview($badCatReq); $badCat = json_decode($badCatResp->getContent(), true);
    $badCatErrors = collect($badCat['data']['errors'] ?? []);
    $catRejected = $badCatErrors->contains(fn($e)=>str_contains(strtolower($e['error']??''),'category'));
    $partnerRejected = $badCatErrors->contains(fn($e)=>str_contains(strtolower($e['error']??''),'partner'));
    rec($results,'Invalid category/partner rejected','Backend validation rejects invalid category and partner', 'categoryRejected='.($catRejected?'1':'0').', partnerRejected='.($partnerRejected?'1':'0').', errors='.$badCatErrors->count(), $catRejected && $partnerRejected);

    // 10. Duplicate detection + confirm
    $token = $clean['data']['token'] ?? null;
    $confirmReq = \Illuminate\Http\Request::create('/api/admin/finance/partner-expenses/import-confirm', 'POST', ['token'=>$token]);
    $confirmReq->setUserResolver(fn() => $user); app()->instance('request', $confirmReq);
    $confirmResp = $controller->importConfirm($confirmReq); $confirm = json_decode($confirmResp->getContent(), true);
    $imported = $confirm['data']['imported_count'] ?? 0;
    $numbers = $confirm['data']['expense_numbers'] ?? [];
    rec($results,'Valid import confirmed','Valid records imported after confirmation with generated expense numbers', 'imported='.$imported.', numbers='.implode(',', $numbers), ($confirm['success']??false) && $imported===2 && count($numbers)===2);

    $reFile = new \Illuminate\Http\UploadedFile(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_clean.xlsx', 'tmp_all_edit_clean.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $reReq = \Illuminate\Http\Request::create('/api/admin/finance/partner-expenses/import-preview', 'POST');
    $reReq->files->set('file', $reFile); $reReq->setUserResolver(fn() => $user); app()->instance('request', $reReq);
    $reResp = $controller->importPreview($reReq); $re = json_decode($reResp->getContent(), true);
    $reOk = !($re['data']['can_confirm'] ?? true) || (($re['data']['summary']['valid_new_rows'] ?? -1) === 0);
    rec($results,'Duplicate upload rejected','No duplicate expenses', 'can_confirm='.(($re['data']['can_confirm']??false)?'1':'0').', valid_new='.($re['data']['summary']['valid_new_rows']??-1).', errors='.count($re['data']['errors']??[]), $reOk);

} catch (\Throwable $e) {
    rec($results,'TEST EXECUTION','Complete','Exception: '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine(), false);
} finally {
    \Illuminate\Support\Facades\DB::rollBack();
    @unlink(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit.xlsx');
    @unlink(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_filled.xlsx');
    @unlink(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_clean.xlsx');
    @unlink(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_bad.xlsx');
    @unlink(getcwd().DIRECTORY_SEPARATOR.'tmp_all_edit_badcat.xlsx');
}

echo json_encode($results, JSON_PRETTY_PRINT);
