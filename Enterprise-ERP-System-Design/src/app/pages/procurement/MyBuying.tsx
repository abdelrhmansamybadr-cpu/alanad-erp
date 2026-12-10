import { useState } from "react";
import { toast } from "sonner";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { useI18n } from "../../context/I18nContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { ProcurementNav } from "../../components/procurement/common";
import { SList, SLine, n2 } from "./Sourcing";

/** the buyer on his phone: what to buy, how much is still needed, the price to aim for; record what was bought */
export function MyBuying() {
  const { isRTL } = useI18n();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const lists = useApi<SList[]>("/sourcing/my");
  const suppliers = useApi<{ id: number; name: string }[]>("/suppliers");
  const [f, setF] = useState<{ line: SLine; supplier_id: string; market: string; kg: string; price: string; stock_price: string; reason: string } | null>(null);
  const [error, setError] = useState("");
  const kg = Number(f?.kg) || 0;
  const over = f ? Math.max(0, kg - f.line.remaining_kg - f.line.remaining_stock_kg) : 0;
  const toStock = f ? Math.max(0, kg - f.line.remaining_kg) : 0;

  const save = async () => {
    if (!f) return;
    setError("");
    try {
      await post(`/sourcing/lines/${f.line.id}/buy`, { supplier_id: Number(f.supplier_id), market_name: f.market, kg, price_per_kg: Number(f.price), stock_price_per_kg: f.stock_price ? Number(f.stock_price) : undefined, extra_reason: f.reason || undefined });
      toast.success(over > 0 ? T("Recorded: the extra waits for your head", "تم التسجيل: الزيادة بانتظار موافقة رئيسك") : T("Recorded and sent for quality and Finance", "تم التسجيل وأُرسل للجودة والمالية"));
      setF(null); lists.reload();
    } catch (e: any) { setError(e.message); }
  };

  return (
    <div className="space-y-4 max-w-2xl">
      <ProcurementNav />
      <h1 className="text-2xl font-bold">{T("My buying", "مشترياتي")}</h1>
      <ErrorBox message={lists.error || error} />
      {lists.data && lists.data.length === 0 && <p className="text-muted-foreground">{T("Nothing to buy right now.", "لا يوجد شيء للشراء الآن.")}</p>}
      {lists.data?.map((l) => (
        <div key={l.id} className="space-y-3">
          <p className="text-sm text-muted-foreground">{l.number} · {l.customer_name}{l.needed_by ? <> · {T("needed by", "مطلوب قبل")} <span dir="ltr">{l.needed_by}</span></> : null}</p>
          {l.lines.map((x) => (
            <Card key={x.id} className="p-4 space-y-2">
              <div className="flex items-center justify-between">
                <span className="text-lg font-semibold">{nm(isRTL, x.item_name, x.item_name_ar)}</span>
                {x.pending_extra > 0 && <Badge className="bg-amber-500 hover:bg-amber-500">{T("waiting for your head", "بانتظار رئيسك")}</Badge>}
              </div>
              <div className="grid grid-cols-3 gap-2 text-center">
                <div className="rounded-lg bg-muted p-2"><p className="text-xs text-muted-foreground">{T("Still needed", "المتبقي")}</p><p className="text-xl font-bold" dir="ltr">{x.remaining_kg} kg</p></div>
                <div className="rounded-lg bg-muted p-2"><p className="text-xs text-muted-foreground">{T("For stock", "للمخزون")}</p><p className="text-xl font-bold" dir="ltr">{x.remaining_stock_kg} kg</p></div>
                <div className="rounded-lg bg-emerald-50 p-2"><p className="text-xs text-muted-foreground">{T("Aim for (per kg)", "السعر المتوقع/كجم")}</p><p className="text-xl font-bold text-emerald-800" dir="ltr">{n2(x.expected_price_per_kg)}</p></div>
              </div>
              {f?.line.id === x.id ? (
                <div className="space-y-2 border-t pt-2">
                  <Field id="mb_s" label={T("Bought from (trader / farm)", "اشتريت من (تاجر / مزرعة)")}><select id="mb_s" className={selectClass} value={f.supplier_id} onChange={(e) => setF({ ...f, supplier_id: e.target.value })}><option value="">…</option>{suppliers.data?.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></Field>
                  <Field id="mb_m" label={T("Market / place", "السوق / المكان")}><Input id="mb_m" value={f.market} onChange={(e) => setF({ ...f, market: e.target.value })} /></Field>
                  <div className="grid grid-cols-2 gap-2">
                    <Field id="mb_k" label={T("kg bought", "الكمية (كجم)")}><Input id="mb_k" type="number" inputMode="decimal" dir="ltr" value={f.kg} onChange={(e) => setF({ ...f, kg: e.target.value })} /></Field>
                    <Field id="mb_p" label={T("Price per kg", "السعر/كجم")}><Input id="mb_p" type="number" inputMode="decimal" step="0.01" dir="ltr" value={f.price} onChange={(e) => setF({ ...f, price: e.target.value })} /></Field>
                  </div>
                  {toStock > 0 && <Field id="mb_sp" label={T(`Price per kg of the ${Math.round(toStock * 1000) / 1000} kg for stock (if different)`, `سعر الكيلو لـ ${Math.round(toStock * 1000) / 1000} كجم للمخزون (إن اختلف)`)}><Input id="mb_sp" type="number" inputMode="decimal" step="0.01" dir="ltr" value={f.stock_price} onChange={(e) => setF({ ...f, stock_price: e.target.value })} /></Field>}
                  {over > 0 && <Field id="mb_r" label={T(`${Math.round(over * 1000) / 1000} kg more than asked: why? (your head decides)`, `${Math.round(over * 1000) / 1000} كجم أكثر من المطلوب: لماذا؟ (يقرر رئيسك)`)}><Input id="mb_r" value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} /></Field>}
                  <div className="flex gap-2"><Button className="flex-1" disabled={!f.supplier_id || !f.market || kg <= 0 || !Number(f.price) || (over > 0 && !f.reason.trim())} onClick={save}>{T("Record", "تسجيل")}</Button><Button variant="ghost" onClick={() => setF(null)}>{T("Cancel", "إلغاء")}</Button></div>
                </div>
              ) : <Button className="w-full" onClick={() => setF({ line: x, supplier_id: "", market: "", kg: String(x.remaining_kg || ""), price: "", stock_price: "", reason: "" })}>{T("I bought it", "اشتريت")}</Button>}
            </Card>
          ))}
        </div>
      ))}
    </div>
  );
}
