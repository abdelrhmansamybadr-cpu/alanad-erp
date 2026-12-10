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
import { ErrorBox, nm } from "../../components/inventory/common";
import { ProcurementNav } from "../../components/procurement/common";
import { n2 } from "./Sourcing";

interface Est { user_id: number; user_name: string; price_per_kg: number; market: string | null; note: string | null }
interface Row { item_id: number; name: string; name_ar: string | null; weeks: { week_start: string; avg: number | null; kg: number; min: number | null; max: number | null }[]; avg_4_weeks: number | null; lowest: number | null; highest: number | null;
  trend_pct: number | null; last_week_decided: number | null; decided: { price: number; note: string | null } | null; estimates?: Est[]; estimates_median?: number | null; estimates_spread?: number | null; suggested?: number | null; my_estimate?: Est | null }
interface Board { week: { week_start: string; week_end: string; meeting_date: string; status: string }; is_head: boolean; buyers_who_estimated: number; items: Row[] }

/** the weekly pricing meeting: buyers enter next week's expected price per item, the head sees the history, the estimates and a suggestion, and decides */
export function PricingWeek() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const b = useApi<Board>("/price-weeks");
  const [mine, setMine] = useState<Record<number, { price: string; market: string }>>({});
  const [dec, setDec] = useState<Record<number, string>>({});
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const open = b.data?.week.status === "Open";
  const go = async (fn: () => Promise<unknown>, ok: string) => { setError(""); try { await fn(); toast.success(ok); b.reload(); } catch (e: any) { setError(e.message); } };

  return (
    <div className="space-y-6">
      <ProcurementNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Weekly prices", "أسعار الأسبوع")}</h1>
        {b.data && <p className="text-muted-foreground mt-1">{T("Week", "أسبوع")} <span dir="ltr">{b.data.week.week_start} → {b.data.week.week_end}</span> · {T("meeting", "الاجتماع")} <span dir="ltr">{b.data.week.meeting_date}</span> · {b.data.buyers_who_estimated} {T("buyers estimated", "مندوبين أدخلوا")} ·
          {open ? <Badge className="ms-2 bg-sky-600 hover:bg-sky-600">{T("open for estimates", "مفتوح للتقديرات")}</Badge> : <Badge className="ms-2 bg-emerald-600 hover:bg-emerald-600">{T("decided", "تم القرار")}</Badge>}</p>}
        <p className="text-sm text-muted-foreground mt-1">{T("Each buyer enters what he expects to pay next week from what he sees in the markets. The history is what we really paid. The decided price becomes the price to aim for on new orders and purchase lists.", "يدخل كل مندوب السعر الذي يتوقعه للأسبوع القادم مما يراه في الأسواق. والتاريخ هو ما دفعناه فعلاً. والسعر المعتمد يصبح السعر المتوقع على الطلبيات وقوائم الشراء الجديدة.")}</p>
      </div>
      <ErrorBox message={b.error || error} />
      {b.data && (
        <Card className="p-6 overflow-x-auto">
          <Table>
            <TableHeader><TableRow>
              <TableHead className={align}>{T("Item", "الصنف")}</TableHead><TableHead className={align}>{T("Paid, last 4 weeks", "المدفوع آخر 4 أسابيع")}</TableHead><TableHead className={align}>{T("Avg / low / high", "متوسط / أدنى / أعلى")}</TableHead>
              <TableHead className={align}>{T("Trend", "الاتجاه")}</TableHead><TableHead className={align}>{T("Last week decided", "معتمد الأسبوع الماضي")}</TableHead>
              {b.data.is_head ? <><TableHead className={align}>{T("Buyers' estimates", "تقديرات المندوبين")}</TableHead><TableHead className={align}>{T("Suggested", "المقترح")}</TableHead><TableHead className={align}>{T("Decide", "القرار")}</TableHead></>
                : <TableHead className={align}>{T("My estimate (SAR/kg) and market", "تقديري (ريال/كجم) والسوق")}</TableHead>}
            </TableRow></TableHeader>
            <TableBody>
              {b.data.items.map((r) => (
                <TableRow key={r.item_id}>
                  <TableCell className="font-medium">{nm(isRTL, r.name, r.name_ar)}</TableCell>
                  <TableCell dir="ltr" className="text-xs font-mono">{r.weeks.map((w) => (w.avg === null ? "—" : n2(w.avg))).join(" · ")}</TableCell>
                  <TableCell dir="ltr" className="font-mono text-sm">{n2(r.avg_4_weeks)} / {n2(r.lowest)} / {n2(r.highest)}</TableCell>
                  <TableCell dir="ltr" className={r.trend_pct === null ? "" : r.trend_pct > 0 ? "text-red-700" : "text-emerald-700"}>{r.trend_pct === null ? "—" : `${r.trend_pct > 0 ? "▲" : "▼"} ${Math.abs(r.trend_pct)}%`}</TableCell>
                  <TableCell dir="ltr" className="font-mono">{n2(r.last_week_decided)}</TableCell>
                  {b.data!.is_head ? <>
                    <TableCell className="text-xs">{(r.estimates ?? []).map((e) => <span key={e.user_id} className="block"><span dir="ltr" className="font-mono">{n2(e.price_per_kg)}</span> · {e.user_name}{e.market ? ` · ${e.market}` : ""}{e.note ? ` · ${e.note}` : ""}</span>)}
                      {r.estimates_median !== null && r.estimates_median !== undefined && <span className="block text-muted-foreground">{T("median", "الوسيط")} <span dir="ltr">{n2(r.estimates_median)}</span>, {T("spread", "الفرق")} <span dir="ltr">{n2(r.estimates_spread)}</span></span>}</TableCell>
                    <TableCell dir="ltr" className="font-mono font-semibold text-sky-800">{n2(r.suggested)}</TableCell>
                    <TableCell><Input aria-label={`decide ${r.name}`} className={`w-24 ${r.decided ? "border-emerald-500" : ""}`} type="number" step="0.01" dir="ltr" placeholder={r.decided ? String(r.decided.price) : r.suggested ? String(r.suggested) : ""} value={dec[r.item_id] ?? ""} onChange={(e) => setDec((s) => ({ ...s, [r.item_id]: e.target.value }))} /></TableCell>
                  </> : <TableCell className="flex gap-1">{open ? <>
                    <Input aria-label={`estimate ${r.name}`} className="w-24" type="number" inputMode="decimal" step="0.01" dir="ltr" placeholder={r.my_estimate ? String(r.my_estimate.price_per_kg) : ""} value={mine[r.item_id]?.price ?? ""} onChange={(e) => setMine((s) => ({ ...s, [r.item_id]: { price: e.target.value, market: s[r.item_id]?.market ?? r.my_estimate?.market ?? "" } }))} />
                    <Input aria-label={`market ${r.name}`} placeholder={T("market", "السوق")} value={mine[r.item_id]?.market ?? r.my_estimate?.market ?? ""} onChange={(e) => setMine((s) => ({ ...s, [r.item_id]: { price: s[r.item_id]?.price ?? "", market: e.target.value } }))} /></>
                    : <span dir="ltr" className="font-mono">{r.decided ? n2(r.decided.price) : "—"}</span>}</TableCell>}
                </TableRow>
              ))}
            </TableBody>
          </Table>
          <div className="flex gap-2 mt-4">
            {open && can("price-weeks", "create") && !b.data.is_head && <Button disabled={!Object.values(mine).some((v) => Number(v.price) > 0)} onClick={() => go(() => post("/price-weeks/estimates", { estimates: Object.entries(mine).filter(([, v]) => Number(v.price) > 0).map(([k, v]) => ({ item_id: Number(k), price_per_kg: Number(v.price), market: v.market || undefined })) }).then(() => setMine({})), T("Estimates saved", "تم حفظ التقديرات"))}>{T("Save my estimates", "حفظ تقديراتي")}</Button>}
            {b.data.is_head && open && <>
              <Button variant="outline" onClick={() => setDec(Object.fromEntries(b.data!.items.filter((r) => r.suggested).map((r) => [r.item_id, String(r.suggested)])))}>{T("Fill with the suggestions", "تعبئة بالمقترح")}</Button>
              <Button disabled={!Object.values(dec).some((v) => Number(v) > 0)} onClick={() => go(() => post("/price-weeks/decide", { prices: Object.entries(dec).filter(([, v]) => Number(v) > 0).map(([k, v]) => ({ item_id: Number(k), price_per_kg: Number(v) })) }), T("Prices decided and the buyers told", "تم اعتماد الأسعار وإبلاغ المندوبين"))}>{T("Decide next week's prices", "اعتماد أسعار الأسبوع القادم")}</Button>
            </>}
            {b.data.is_head && !open && <Button variant="outline" onClick={() => go(() => post("/price-weeks/decide", { reopen: true, prices: b.data!.items.filter((r) => r.decided).map((r) => ({ item_id: r.item_id, price_per_kg: Number(dec[r.item_id] || r.decided!.price) })) }), T("Updated", "تم التحديث"))}>{T("Change the decided prices", "تعديل الأسعار المعتمدة")}</Button>}
          </div>
        </Card>
      )}
    </div>
  );
}
