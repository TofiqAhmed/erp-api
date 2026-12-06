const fs=require('fs');
function edit(p,fn){let s=fs.readFileSync(p,'utf8');const crlf=s.includes('\r\n');s=s.replace(/\r\n/g,'\n');const rep=(a,b)=>{if(!s.includes(a))throw new Error(p+' missing '+a.slice(0,60));s=s.replace(a,b)};fn(rep);if(crlf)s=s.replace(/\n/g,'\r\n');fs.writeFileSync(p,s)}
edit('routes/api/v1/inventory.php',rep=>{
 rep("use App\Modules\Inventory\Http\Controllers\Api\V1\SaleImportController;","use App\Modules\Inventory\Http\Controllers\Api\V1\BranchClosedDayController;\nuse App\Modules\Inventory\Http\Controllers\Api\V1\SaleImportController;");
 rep("    Route::get('sales/{saleImport}', [SaleImportController::class, 'show']);","    Route::post('sales/closed-days', [BranchClosedDayController::class, 'store']);\n    Route::delete('sales/closed-days/{closedDay}', [BranchClosedDayController::class, 'destroy']);\n    Route::get('sales/{saleImport}', [SaleImportController::class, 'show']);");
});
