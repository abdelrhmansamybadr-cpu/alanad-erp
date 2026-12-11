import { useState } from "react";
import { toast } from "sonner";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, selectClass, nm } from "../../components/inventory/common";
import { ProcurementNav } from "../../components/procurement/common";
import { FinanceListPanel } from "../../components/operations/panels";

export interface Buy { id: number; buyer_name: string; supplier_name: string; market_name: string; kg_for_order: number; price_order_per_kg: number; kg_for_stock: number; price_stock_per_kg: number; extra_kg: number; extra_reason: string | null; status: string; mp_number: string | null; mp_status: string | null; created_at: string }
export interface SLine { id: number; item_id: number; item_name: string; item_name_ar: string | null; need_kg: number; stock_extra_kg: number; extra_reason: string | null; expected_price_per_kg: number | null; max_price_per_kg?: number | null;
  sell_price_per_kg?: number | null; buyer_id: number | null; buyer_name: string | null; bought_order_kg: number; bought_stock_kg: number; remaining_kg: number; remaining_stock_kg: number; pending_extra: number;
  order_cost?: number; stock_cost?: number; revenue?: number | null; profit?: number | null; buys: Buy[] }
export interface SList { id: number; number: string; customer_name: string | null; needed_by: string | null; status: string; store_note: string | null; done: boolean; lines: SLine[]; lines_count?: number;
  totals: { expected_cost: number; expected_complete: boolean; revenue_bought?: number; order_cost?: number; stock_cost?: number; profit?: number; margin_pct?: number | null } }
export const n2 = (v: number | null | undefined) => (v === null || v === undefined ? "—" : Number(v).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }));

/** the purchasing head: lists from the store, who buys what, extras to decide, and the profit of each list */
export function Sourcing() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const [status, setStatus] = useState("Open");
  const lists = useApi<SList[]>(`/sourcing?status=${status}`);
  const buyers = useApi<{ id: number; name: string }[]>("/sourcing/buyers");
  const [open, setOpen] = useState<number | null>(null);
  const d = useApi<SList>(open ? `/sourcing/${open}` : null);
  const [error, setError] = useState("");
  const head = can("sourcing", "approve");
  const align = isRTL ? "text-right" : "text-left";
  const go = async (fn: () => Promise<unknown>, ok: string) => { setError(""); try { await fn(); toast.success(ok); d.reload(); lists.reload(); } catch (e: any) { setError(e.message); } };

  return (
    <div className="space-y-6">
      <ProcurementNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Purchase lists", "قوائم الشراء")}</h1>
        <p className="text-muted-foreground mt-1">{T("What the store sent: for each item the kg the order needs, the extra for stock and its reason, the price to aim for and the most we may pay. Buyers record what they bought; extra above the list waits for you.", "ما أرسله المخزن: لكل صنف الكمية المطلوبة للطلبية والزيادة للمخزون وسببها والسعر المتوقع وأعلى سعر مسموح. المندوبون يسجلون ما اشتروه، وأي زيادة عن القائمة تنتظر قرارك.")}</p>
      </div>
      <div className="flex gap-2">{[["Open", "Open", "مفتوحة"], ["Done", "Bought", "تم شراؤها"], ["", "All", "الكل"]].map(([k, en, ar]) => <Button key={k} size="sm" variant={status === k ? "default" : "outline"} onClick={() => setStatus(k)}>{T(en, ar)}</Button>)}</div>
      <ErrorBox message={lists.error || error} />
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("List", "القائمة")}</TableHead><TableHead className={align}>{T("For", "لـ")}</TableHead><TableHead className={align}>{T("Needed by", "مطلوبة قبل")}</TableHead>
            <TableHead className={align}>{T("Expected cost", "التكلفة المتوقعة")}</TableHead>{head && <TableHead className={align}>{T("Profit so far", "الربح حتى الآن")}</TableHead>}<TableHead className={align}>{T("Status", "الحالة")}</TableHead>
          </TableRow></TableHeader>
          <TableBody>
            {lists.data?.map((l) => (
              <TableRow key={l.id} className={`cursor-pointer ${open === l.id ? "bg-muted" : ""}`} onClick={() => setOpen(l.id)}>
                <TableCell className="font-mono">{l.number}</TableCell><TableCell>{l.customer_name ?? "—"}</TableCell><TableCell dir="ltr" className="text-sm">{l.needed_by ?? "—"}</TableCell>
                <TableCell dir="ltr" className="font-mono">{n2(l.totals.expected_cost)}</TableCell>
                {head && <TableCell dir="ltr" className={`font-mono ${(l.totals.profit ?? 0) < 0 ? "text-red-700" : "text-emerald-700"}`}>{n2(l.totals.profit)}{l.totals.margin_pct !== null && l.totals.margin_pct !== undefined ? ` (${l.totals.margin_pct}%)` : ""}</TableCell>}
                <TableCell><Badge className={l.status === "Done" ? "bg-emerald-600 hover:bg-emerald-600" : l.status === "Cancelled" ? "bg-slate-500 hover:bg-slate-500" : (l as any).ready ? "bg-sky-600 hover:bg-sky-600" : "bg-amber-500 hover:bg-amber-500"}>{l.status === "Done" ? T("Bought", "تم الشراء") : l.status === "Cancelled" ? T("Cancelled", "ملغاة") : (l as any).ready ? T("Buying", "قيد الشراء") : T("Waiting for Finance", "بانتظار المالية")}</Badge></TableCell>
              </TableRow>
            ))}
            {lists.data && lists.data.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{T("No lists", "لا توجد قوائم")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>

      {d.data && (
        <Card className="p-6 space-y-4">
          <div className="flex flex-wrap gap-4 items-center">
            <h2 className="text-xl font-semibold">{d.data.number} · {d.data.customer_name}</h2>
            {d.data.store_note && <span className="text-sm text-muted-foreground">{T("Store", "المخزن")}: {d.data.store_note}</span>}
          </div>
          <FinanceListPanel l={d.data as any} reload={() => { d.reload(); lists.reload(); }} />
          {head && d.data.totals.revenue_bought !== undefined && (
            <div className="grid grid-cols-2 md:grid-cols-5 gap-3 text-sm">
              {[[T("Customer pays (bought kg)", "يدفع العميل (الكمية المشتراة)"), d.data.totals.revenue_bought], [T("Cost of the order kg", "تكلفة كمية الطلبية"), d.data.totals.order_cost], [T("Profit", "الربح"), d.data.totals.profit],
                [T("Margin", "نسبة الربح"), d.data.totals.margin_pct !== null && d.data.totals.margin_pct !== undefined ? `${d.data.totals.margin_pct}%` : "—"], [T("Bought for stock", "مشتريات للمخزون"), d.data.totals.stock_cost]].map(([k, v]) => (
                <div key={String(k)} className="border rounded-lg p-3"><p className="text-xs text-muted-foreground">{k}</p><p className="font-bold" dir="ltr">{typeof v === "number" ? n2(v) : v}</p></div>))}
            </div>
          )}
          {d.data.lines.map((l) => (
            <div key={l.id} className="border rounded-lg p-4 space-y-2">
              <div className="flex flex-wrap items-center gap-3">
                <span className="font-semibold">{nm(isRTL, l.item_name, l.item_name_ar)}</span>
                <span className="text-sm" dir="ltr">{T("order", "للطلبية")} {l.need_kg} kg · {T("bought", "تم")} {l.bought_order_kg} · {T("left", "متبقي")} <b>{l.remaining_kg}</b></span>
                {l.stock_extra_kg > 0 && <span className="text-sm text-violet-700">{T("+ stock", "+ للمخزون")} {l.stock_extra_kg} kg ({l.extra_reason})</span>}
                <span className="text-sm">{T("aim", "السعر المتوقع")} <b dir="ltr">{n2(l.expected_price_per_kg)}</b>{head && <> · {T("pay at most", "الحد الأعلى")} <b dir="ltr" className="text-emerald-800">{n2(l.max_price_per_kg)}</b> · {T("we sell at", "نبيع بـ")} <span dir="ltr">{n2(l.sell_price_per_kg)}</span></>}</span>
                {head && <select aria-label="buyer" className={`${selectClass} w-44 ms-auto`} value={l.buyer_id ?? ""} onChange={(e) => go(() => post(`/sourcing/lines/${l.id}/assign`, { buyer_id: e.target.value ? Number(e.target.value) : null }), T("Given", "تم التكليف"))}>
                  <option value="">{T("any buyer", "أي مندوب")}</option>{buyers.data?.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>}
              </div>
              {l.buys.map((b) => (
                <div key={b.id} className={`text-sm rounded p-2 ${b.status === "Pending" ? "bg-amber-50" : "bg-muted/40"}`}>
                  <span>{b.buyer_name} · {b.market_name} · {b.supplier_name} · </span>
                  <span dir="ltr">{b.kg_for_order} kg × {b.price_order_per_kg}{b.kg_for_stock > 0 ? ` + ${b.kg_for_stock} kg × ${b.price_stock_per_kg} (${T("stock", "مخزون")})` : ""}</span>
                  {b.mp_number && <span className="text-muted-foreground"> · {T("market purchase", "شراء سوق")} {b.mp_number}</span>}
                  {b.status === "Pending" && <span className="block mt-1"><b>{T("Extra", "زيادة")} {b.extra_kg} kg</b>: {b.extra_reason}
                    {head && <span className="ms-2"><Button size="sm" onClick={() => go(() => post(`/sourcing/buys/${b.id}/decide`, { action: "approve" }), T("Approved: kept for stock", "تمت الموافقة: للمخزون"))}>{T("Keep for stock", "موافقة للمخزون")}</Button>{" "}
                      <Button size="sm" variant="outline" onClick={() => go(() => post(`/sourcing/buys/${b.id}/decide`, { action: "reject" }), T("Only the list quantity", "فقط كمية القائمة"))}>{T("Only what was asked", "فقط المطلوب")}</Button></span>}</span>}
                  {head && b.status !== "Pending" && l.sell_price_per_kg ? <span className={`ms-2 ${(l.sell_price_per_kg - b.price_order_per_kg) < 0 ? "text-red-700" : "text-emerald-700"}`}>{T("margin", "ربح")} {Math.round((l.sell_price_per_kg - b.price_order_per_kg) / l.sell_price_per_kg * 1000) / 10}%</span> : null}
                </div>
              ))}
            </div>
          ))}
        </Card>
      )}
    </div>
  );
}
