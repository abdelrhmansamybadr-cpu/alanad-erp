import { useState } from "react";
import { Link, useNavigate } from "react-router";
import { toast } from "sonner";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, selectClass, nm } from "../../components/inventory/common";
import { ProductionNav, Spec } from "../../components/production/common";

interface QLine { item_id: number; item_name: string; item_name_ar: string | null; qty_kg: number; reserved_kg: number; shortage_kg: number }
interface QOrder { id: number; number: string; customer_name: string; due_date: string | null; status: string; inbound_number: string | null; finance_hold: boolean; finance_hold_reason: string | null; contract_grade: string | null;
  lines: QLine[]; prep_orders: { id: number; number: string; status: string; planned_input_kg: number | null; output_kg: number | null; waste_kg: number | null }[] }
const GRADE: Record<string, [string, string]> = { A: ["High", "عالية"], B: ["Second", "درجة ثانية"], C: ["Low", "منخفضة"] };

/** the head of preparation: the confirmed client orders to prepare, oldest delivery first; open a preparation order for one (he may take more than needed) */
export function PrepQueue() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const nav = useNavigate();
  const q = useApi<QOrder[]>("/prep-orders/queue");
  const specs = useApi<Spec[]>("/prep-specs");
  const [f, setF] = useState<Record<number, { spec: string; kg: string }>>({});
  const [error, setError] = useState("");
  const start = async (o: QOrder) => {
    setError("");
    try { const r = await post<{ id: number }>("/prep-orders", { spec_id: Number(f[o.id].spec), planned_input_kg: Number(f[o.id].kg), client_order_id: o.id, notes: `For ${o.number} (${o.customer_name})` }); toast.success(T("Preparation order opened", "تم فتح أمر التجهيز")); nav(`/production/orders/${r.id}`); }
    catch (e: any) { setError(e.message); }
  };

  return (
    <div className="space-y-6">
      <ProductionNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Client orders to prepare", "طلبيات للتجهيز")}</h1>
        <p className="text-muted-foreground mt-1">{T("The confirmed client orders, the earliest delivery first. Open a preparation order for one: you may take more from the store than the order needs; sorting comes first, and what is good goes back to the store.", "طلبيات العملاء المؤكدة، الأقرب تسليماً أولاً. افتح أمر تجهيز لأي منها، ويمكنك أخذ كمية أكبر من المطلوب من المخزن. الفرز أولاً، والجيد يعود للمخزن.")}</p>
      </div>
      <ErrorBox message={q.error || error} />
      {q.data?.map((o) => (
        <Card key={o.id} className={`p-5 space-y-3 ${o.finance_hold ? "border-red-400" : ""}`}>
          <div className="flex flex-wrap items-center gap-3">
            <span className="font-semibold">{o.customer_name}</span><span className="font-mono text-sm">{o.number}</span>
            {o.due_date && <Badge variant="outline">{T("deliver", "التسليم")} <span dir="ltr" className="ms-1">{o.due_date}</span></Badge>}
            {o.contract_grade && <Badge className="bg-violet-600 hover:bg-violet-600">{T("contract grade", "درجة العقد")}: {T(GRADE[o.contract_grade][0], GRADE[o.contract_grade][1])}</Badge>}
            {o.finance_hold && <Badge className="bg-red-600 hover:bg-red-600">{T("stopped by Finance", "أوقفتها المالية")}: {o.finance_hold_reason}</Badge>}
          </div>
          <div className="text-sm space-y-1">{o.lines.map((l) => <p key={l.item_id}>{nm(isRTL, l.item_name, l.item_name_ar)}: <span dir="ltr">{l.qty_kg} kg</span> · {T("held in stock", "محجوز")} <span dir="ltr">{l.reserved_kg}</span>{l.shortage_kg > 0 && <span className="text-red-700"> · {T("short", "ناقص")} <span dir="ltr">{l.shortage_kg}</span></span>}</p>)}</div>
          {o.prep_orders.length > 0 && <div className="flex flex-wrap gap-2">{o.prep_orders.map((p) => <Link key={p.id} to={`/production/orders/${p.id}`}><Badge variant="outline" className="cursor-pointer">{p.number} · {p.status}{p.waste_kg ? ` · ${T("lost", "هالك")} ${p.waste_kg} kg` : ""}</Badge></Link>)}</div>}
          {can("prep-orders", "create") && !o.finance_hold && (
            <div className="flex flex-wrap gap-2 items-center">
              <select aria-label="spec" className={`${selectClass} w-64`} value={f[o.id]?.spec ?? ""} onChange={(e) => setF((s) => ({ ...s, [o.id]: { spec: e.target.value, kg: s[o.id]?.kg ?? String(o.lines.reduce((t, l) => t + l.qty_kg, 0)) } }))}>
                <option value="">{T("How to prepare it (specification)…", "طريقة التجهيز (المواصفة)…")}</option>{specs.data?.map((s) => <option key={s.id} value={s.id}>{nm(isRTL, s.name_en, s.name_ar)}</option>)}
              </select>
              <Input aria-label="kg" className="w-32" type="number" dir="ltr" placeholder={T("kg from store", "كجم من المخزن")} value={f[o.id]?.kg ?? ""} onChange={(e) => setF((s) => ({ ...s, [o.id]: { spec: s[o.id]?.spec ?? "", kg: e.target.value } }))} />
              <Button disabled={!f[o.id]?.spec || !Number(f[o.id]?.kg)} onClick={() => start(o)}>{T("Open preparation order", "فتح أمر تجهيز")}</Button>
            </div>
          )}
        </Card>
      ))}
      {q.data && q.data.length === 0 && <p className="text-muted-foreground">{T("No client order waits for preparation.", "لا توجد طلبيات بانتظار التجهيز.")}</p>}
    </div>
  );
}
