<?php
namespace App\Http\Controllers;
use App\Models\Quotation; use App\Models\Invoice; use Illuminate\Http\Request;
class QuotationController extends CrudController {protected string $model=Quotation::class; protected array $rules=['customer_id'=>'required|string|exists:customers,customer_id','customer_name'=>'nullable|string','status'=>'nullable|string','items'=>'required|array|min:1','discount'=>'nullable|numeric|min:0','tax'=>'nullable|numeric|min:0','valid_until'=>'nullable|date']; protected function searchColumns():array{return ['quotation_no','customer_id','customer_name','status'];} public function store(Request $r){$d=$r->validate($this->rules);$n=Quotation::count()+1;$d['quotation_no']='HFL-QTN-'.str_pad((string)$n,6,'0',STR_PAD_LEFT);$d=$this->totals($d);$q=Quotation::create($d);return $this->ok($q,'Created');}
    public function accept($id)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
            // Serialize requests accepting the same quotation. The invoice and
            // status change must commit together or both roll back.
            $q = Quotation::where('is_test', false)->lockForUpdate()->findOrFail($id);
            if (!\App\Models\Customer::where('customer_id', $q->customer_id)->exists()) {
                return $this->fail('Quotation has an invalid Customer ID. Please correct it before accepting.', ['customer_id' => ['Customer ID does not exist.']], 422);
            }

            // Existing links may predate this fix. Never create a second invoice
            // or silently repair ambiguous historical financial records.
            $linked = Invoice::where('quotation_id', (string) $q->id)
                ->orderBy('id')->limit(2)->get();
            if ($linked->isNotEmpty()) {
                $inv = $linked->first();
                if ($linked->count() !== 1 || $q->status !== 'Accepted'
                    || (bool) $inv->is_test
                    || (string) $inv->customer_id !== (string) $q->customer_id
                    || in_array(strtolower(trim((string) $inv->status)), ['void', 'voided', 'cancelled'], true)) {
                    return $this->fail('Quotation invoice link requires reconciliation.', [], 409);
                }

                return $this->ok(['quotation' => $q, 'invoice' => $inv], 'Quotation already accepted');
            }
            if ($q->status === 'Accepted') {
                return $this->fail('Accepted quotation has no linked invoice; reconciliation required.', [], 409);
            }

            $inv = Invoice::create([
                'invoice_no' => 'TMP-INV-'.\Illuminate\Support\Str::uuid(),
                'quotation_id' => $q->id,
                'customer_id' => $q->customer_id,
                'customer_name' => $q->customer_name,
                'status' => 'Unpaid',
                'items' => $q->items ?? [],
                'subtotal' => $q->subtotal,
                'discount' => $q->discount,
                'tax' => $q->tax,
                'grand_total' => $q->grand_total,
                'paid_amount' => 0,
                'outstanding' => $q->grand_total,
            ]);
            // Match InvoiceController's existing ID-based numbering convention.
            $inv->invoice_no = 'HFL-INV-'.now()->format('Ymd').'-'.str_pad((string) $inv->id, 6, '0', STR_PAD_LEFT);
            $inv->save();
            $q->update(['status' => 'Accepted']);

            return $this->ok(['quotation' => $q, 'invoice' => $inv], 'Quotation accepted and invoice created');
        }, 3);
    }
    private function totals(array $d){$subtotal=collect($d['items']??[])->sum(fn($x)=>(float)($x['amount']??0));$discount=min($subtotal,(float)($d['discount']??0));$tax=max(0,(float)($d['tax']??0));$d['subtotal']=$subtotal;$d['discount']=$discount;$d['tax']=$tax;$d['grand_total']=max(0,$subtotal-$discount+$tax);return $d;}}
