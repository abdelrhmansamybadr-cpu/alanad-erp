import { useEffect, useState } from "react";
import { Link, useParams } from "react-router";
import { toast } from "sonner";
import { Plus, Trash2 } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post, put } from "../../hooks/useApi";
import { API_BASE, tokenStorage } from "../../services/api";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { SalesNav } from "../../components/sales/SalesNav";
import { IO_STATUS } from "./InboundOrders";
import { FinanceStopPanel } from "../../components/operations/panels";

interface Line { id?: number; line_no?: number; raw_name: string; item_id: number | null; item_name?: string; item_name_ar?: string | null; qty: number; unit: string; kg_per_unit: number; qty_kg?: number;
  customer_price: number | null; customer_price_per: "unit" | "kg"; sell_price_per_kg?: number | null; expected_buy_per_kg?: number | null; max_buy_per_kg?: number | null; confidence?: number | null;
  revenue?: number | null; expected_cost?: number | null; expected_margin_pct?: number | null; below_margin?: boolean; note?: string | null }
interface Detail { id: number; number: string; source: string; customer_id: number | null; customer_name: string | null; email_from: string | null; email_subject: string | null; email_body: string | null;
  extraction: string; extraction_note: string | null; customer_ref: string | null; order_date: string | null; delivery_date: string | null; target_margin_pct: number | null; status: string; reject_reason: string | null;
  store_status: string | null; store_note: string | null; has_file: boolean; lines: Line[]; total_kg: number; unmatched_lines: number; client_order_id: number | null; sourcing_list_id: number | null; sourcing_number?: string | null;
  totals?: { revenue: number; expected_cost: number; expected_profit: number; expected_margin_pct: number | null; complete: boolean } }
interface Check { lines: { item_id: number; item_name: string; needed_kg: number; free_kg: number; shortage_kg: number }[] }
const UNITS: [string, string, string][] = [["kg", "kg", "كيلو"], ["box", "box", "صندوق"], ["carton", "carton", "كرتون"], ["bag", "bag", "كيس"], ["piece", "piece", "حبة"], ["bunch", "bunch", "ربطة"], ["tray", "tray", "طبق"], ["pack", "pack", "عبوة"]];
const n2 = (v: number | null | undefined) => (v === null || v === undefined ? "—" : Number(v).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }));

export function InboundOrderDetail() {
  const { id } = useParams();
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const o = useApi<Detail>(`/inbound-orders/${id}`);
  const items = useApi<{ id: number; name: string; name_ar: string | null }[]>("/items");
  const customers = useApi<{ id: number; name: string }[]>(can("inbound-orders", "create") ? "/customers" : null);
  const [lines, setLines] = useState<Line[]>([]);
  const [head, setHead] = useState<{ customer_id: string; customer_ref: string; delivery_date: string; target_margin_pct: string }>({ customer_id: "", customer_ref: "", delivery_date: "", target_margin_pct: "" });
  const [pdf, setPdf] = useState<string | null>(null);
  const [check, setCheck] = useState<Check | null>(null);
  const [extras, setExtras] = useState<Record<number, { kg: string; reason: string }>>({});
  const [note, setNote] = useState("");
  const [reject, setReject] = useState<string | null>(null);
  const [error, setError] = useState("");
  const d = o.data;
  const editable = d?.status === "New" && can("inbound-orders", "edit");
  const align = isRTL ? "text-right" : "text-left";

  useEffect(() => { if (d) { setLines(d.lines); setHead({ customer_id: d.customer_id ? String(d.customer_id) : "", customer_ref: d.customer_ref ?? "", delivery_date: d.delivery_date ?? "", target_margin_pct: d.target_margin_pct !== null ? String(d.target_margin_pct) : "" }); } }, [d]);
  useEffect(() => {
    if (!d?.has_file) return;
    let url = "";
    fetch(`${API_BASE}/inbound-orders/${d.id}/file`, { headers: { Authorization: `Bearer ${tokenStorage.get()}`, ...(tokenStorage.getCompany() ? { "X-Company-Id": String(tokenStorage.getCompany()) } : {}) } })
      .then((r) => (r.ok ? r.blob() : null)).then((b) => { if (b) { url = URL.createObjectURL(b); setPdf(url); } });
    return () => { if (url) URL.revokeObjectURL(url); };
  }, [d?.id, d?.has_file]);

  const go = async (fn: () => Promise<any>, ok: string) => { setError(""); try { await fn(); toast.success(ok); await o.reload(); } catch (e: any) { setError(e.message); } };
  const payload = () => ({ customer_id: head.customer_id ? Number(head.customer_id) : null, customer_ref: head.customer_ref, delivery_date: head.delivery_date || undefined,
    target_margin_pct: head.target_margin_pct === "" ? undefined : Number(head.target_margin_pct), lines: lines.map((l) => ({ raw_name: l.raw_name, item_id: l.item_id, qty: l.qty, unit: l.unit, kg_per_unit: l.kg_per_unit, customer_price: l.customer_price, customer_price_per: l.customer_price_per, note: l.note })) });
  const save = () => go(() => put(`/inbound-orders/${id}`, payload()), T("Saved and recalculated", "تم الحفظ وإعادة الحساب"));
  const setL = (i: number, patch: Partial<Line>) => setLines((s) => s.map((l, j) => (j === i ? { ...l, ...patch } : l)));
  const runCheck = async () => { setError(""); try { const { apiRequest } = await import("../../services/api"); setCheck(await apiRequest<Check>(`/inbound-orders/${id}/store-check`)); } catch (e: any) { setError(e.message); } };

  if (o.error) return <ErrorBox message={o.error} />;
  if (!d) return <p className="text-muted-foreground">…</p>;
  const money = d.totals !== undefined;

  return (
    <div className="space-y-6">
      <SalesNav />
      <div>
        <Link to="/sales/inbound" className="text-sm text-primary underline">{T("← Incoming orders", "← الطلبيات الواردة")}</Link>
        <div className="flex flex-wrap items-center gap-3 mt-1">
          <h1 className="text-3xl font-bold" dir="ltr">{d.number}</h1>
          <Badge className={IO_STATUS[d.status]?.[2]}>{isRTL ? IO_STATUS[d.status]?.[1] : IO_STATUS[d.status]?.[0]}</Badge>
          {d.store_status && <Badge className={IO_STATUS[d.store_status]?.[2]}>{isRTL ? IO_STATUS[d.store_status]?.[1] : IO_STATUS[d.store_status]?.[0]}</Badge>}
          {d.client_order_id && <Link className="text-sm text-primary underline" to={`/sales/orders/${d.client_order_id}`}>{T("Client order", "طلب العميل")}</Link>}
          {d.sourcing_number && <Link className="text-sm text-primary underline" to="/procurement/sourcing">{T("Purchase list", "قائمة الشراء")} {d.sourcing_number}</Link>}
        </div>
        {d.email_from && <p className="text-sm text-muted-foreground mt-1" dir="ltr">{d.email_from} · {d.email_subject}</p>}
        {d.extraction_note && <p className={`text-sm mt-2 p-2 rounded ${d.extraction === "ai" ? "bg-sky-50 text-sky-900" : "bg-amber-50 text-amber-900"}`}>{d.extraction === "ai" ? T("Read by AI. ", "قُرئت بالذكاء الاصطناعي. ") : ""}{d.extraction_note}</p>}
        {d.reject_reason && <p className="text-sm mt-2 text-red-700">{T("Not accepted", "مرفوضة")}: {d.reject_reason}</p>}
      </div>
      <ErrorBox message={error} />
      <FinanceStopPanel d={d as any} reload={o.reload} />

      <div className={`grid gap-6 ${pdf ? "xl:grid-cols-[2fr_3fr]" : ""}`}>
        {pdf && <Card className="p-2 h-[70vh]"><iframe title="order pdf" src={pdf} className="w-full h-full rounded" /></Card>}
        <div className="space-y-4">
          <Card className="p-4 grid grid-cols-2 lg:grid-cols-4 gap-3">
            <Field id="io_c" label={T("Customer", "العميل")}>
              {editable ? <select id="io_c" className={selectClass} value={head.customer_id} onChange={(e) => setHead({ ...head, customer_id: e.target.value })}><option value="">…</option>{customers.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select> : <p className="py-2">{d.customer_name ?? "—"}</p>}
            </Field>
            <Field id="io_ref" label={T("Their order no.", "رقم طلبهم")}>{editable ? <Input id="io_ref" dir="ltr" value={head.customer_ref} onChange={(e) => setHead({ ...head, customer_ref: e.target.value })} /> : <p className="py-2" dir="ltr">{d.customer_ref ?? "—"}</p>}</Field>
            <Field id="io_dd" label={T("Deliver on", "تاريخ التسليم")}>{editable ? <Input id="io_dd" type="date" value={head.delivery_date} onChange={(e) => setHead({ ...head, delivery_date: e.target.value })} /> : <p className="py-2" dir="ltr">{d.delivery_date ?? "—"}</p>}</Field>
            {money && <Field id="io_m" label={T("Target margin %", "نسبة الربح المستهدفة %")}>{editable ? <Input id="io_m" type="number" step="0.1" dir="ltr" value={head.target_margin_pct} onChange={(e) => setHead({ ...head, target_margin_pct: e.target.value })} /> : <p className="py-2">{d.target_margin_pct ?? "—"}%</p>}</Field>}
          </Card>

          <Card className="p-4 overflow-x-auto">
            <Table>
              <TableHeader><TableRow>
                <TableHead className={align}>{T("As they wrote it", "كما كتبوه")}</TableHead><TableHead className={align}>{T("Our item", "صنفنا")}</TableHead>
                <TableHead className={align}>{T("Qty × unit", "الكمية × الوحدة")}</TableHead><TableHead className={align}>{T("kg / unit", "كجم للوحدة")}</TableHead><TableHead className={align}>{T("Total kg", "إجمالي كجم")}</TableHead>
                {money && <><TableHead className={align}>{T("Their price", "سعرهم")}</TableHead><TableHead className={align}>{T("Our price / kg", "سعرنا/كجم")}</TableHead><TableHead className={align}>{T("Expected buy / kg", "الشراء المتوقع/كجم")}</TableHead>
                  <TableHead className={align}>{T("Pay at most / kg", "أعلى سعر شراء/كجم")}</TableHead><TableHead className={align}>{T("Margin", "الربح")}</TableHead></>}
                {editable && <TableHead />}
              </TableRow></TableHeader>
              <TableBody>
                {lines.map((l, i) => (
                  <TableRow key={i} className={!l.item_id ? "bg-amber-50" : l.below_margin ? "bg-red-50" : ""}>
                    <TableCell className="text-sm min-w-[140px]">{editable ? <Input aria-label={`name ${i + 1}`} value={l.raw_name} onChange={(e) => setL(i, { raw_name: e.target.value })} /> : l.raw_name}
                      {l.confidence !== null && l.confidence !== undefined && l.confidence < 0.7 && <Badge className="mt-1 bg-amber-500 hover:bg-amber-500">{T("check", "تحقق")} {Math.round(l.confidence * 100)}%</Badge>}{l.note && <span className="block text-xs text-muted-foreground">{l.note}</span>}</TableCell>
                    <TableCell className="min-w-[150px]">{editable ? <select aria-label={`item ${i + 1}`} className={selectClass} value={l.item_id ?? ""} onChange={(e) => setL(i, { item_id: e.target.value ? Number(e.target.value) : null })}><option value="">{T("— choose —", "— اختر —")}</option>{items.data?.map((it) => <option key={it.id} value={it.id}>{nm(isRTL, it.name, it.name_ar)}</option>)}</select> : nm(isRTL, l.item_name, l.item_name_ar)}</TableCell>
                    <TableCell className="whitespace-nowrap">{editable ? <span className="flex gap-1"><Input aria-label={`qty ${i + 1}`} className="w-20" type="number" step="0.001" dir="ltr" value={l.qty} onChange={(e) => setL(i, { qty: Number(e.target.value) })} />
                      <select aria-label={`unit ${i + 1}`} className={`${selectClass} w-24`} value={l.unit} onChange={(e) => setL(i, { unit: e.target.value, kg_per_unit: e.target.value === "kg" ? 1 : l.kg_per_unit })}>{UNITS.map(([v, en, ar]) => <option key={v} value={v}>{T(en, ar)}</option>)}</select></span>
                      : <span dir="ltr">{l.qty} {T(UNITS.find((x) => x[0] === l.unit)?.[1] ?? l.unit, UNITS.find((x) => x[0] === l.unit)?.[2] ?? l.unit)}</span>}</TableCell>
                    <TableCell>{editable && l.unit !== "kg" ? <Input aria-label={`kg per unit ${i + 1}`} className="w-20" type="number" step="0.001" dir="ltr" value={l.kg_per_unit} onChange={(e) => setL(i, { kg_per_unit: Number(e.target.value) })} /> : <span dir="ltr">{l.kg_per_unit}</span>}</TableCell>
                    <TableCell dir="ltr" className="font-mono font-semibold">{(Math.round(l.qty * l.kg_per_unit * 1000) / 1000).toLocaleString()}</TableCell>
                    {money && <>
                      <TableCell className="whitespace-nowrap">{editable ? <span className="flex gap-1"><Input aria-label={`their price ${i + 1}`} className="w-20" type="number" step="0.01" dir="ltr" value={l.customer_price ?? ""} onChange={(e) => setL(i, { customer_price: e.target.value === "" ? null : Number(e.target.value) })} />
                        <select aria-label={`price per ${i + 1}`} className={`${selectClass} w-20`} value={l.customer_price_per} onChange={(e) => setL(i, { customer_price_per: e.target.value as "unit" | "kg" })}><option value="unit">{T("/unit", "/وحدة")}</option><option value="kg">{T("/kg", "/كجم")}</option></select></span>
                        : <span dir="ltr">{n2(l.customer_price)} / {l.customer_price_per === "kg" ? "kg" : T("unit", "وحدة")}</span>}</TableCell>
                      <TableCell dir="ltr" className="font-mono">{n2(l.sell_price_per_kg)}</TableCell>
                      <TableCell dir="ltr" className="font-mono">{n2(l.expected_buy_per_kg)}</TableCell>
                      <TableCell dir="ltr" className="font-mono font-semibold text-emerald-800">{n2(l.max_buy_per_kg)}</TableCell>
                      <TableCell dir="ltr" className={`font-mono ${l.below_margin ? "text-red-700 font-bold" : ""}`}>{l.expected_margin_pct !== null && l.expected_margin_pct !== undefined ? `${l.expected_margin_pct}%` : "—"}</TableCell>
                    </>}
                    {editable && <TableCell><Button size="icon" variant="ghost" aria-label="remove" onClick={() => setLines((s) => s.filter((_, j) => j !== i))}><Trash2 className="h-4 w-4" /></Button></TableCell>}
                  </TableRow>
                ))}
              </TableBody>
            </Table>
            {editable && <Button variant="outline" size="sm" className="mt-2 gap-1" onClick={() => setLines((s) => [...s, { raw_name: "", item_id: null, qty: 0, unit: "box", kg_per_unit: 10, customer_price: null, customer_price_per: "unit" }])}><Plus className="h-4 w-4" />{T("Line", "بند")}</Button>}
            <p className="text-sm mt-3" dir="ltr">{T("Total", "الإجمالي")}: <b>{(Math.round(lines.reduce((s, l) => s + l.qty * l.kg_per_unit, 0))).toLocaleString()} kg</b>
              {money && d.totals && <> · {T("revenue", "الإيراد")} <b>{n2(d.totals.revenue)}</b> · {T("expected cost", "التكلفة المتوقعة")} <b>{n2(d.totals.expected_cost)}</b> · {T("profit", "الربح")} <b className={d.totals.expected_profit < 0 ? "text-red-700" : "text-emerald-700"}>{n2(d.totals.expected_profit)} ({d.totals.expected_margin_pct ?? "—"}%)</b>{!d.totals.complete && <span className="text-amber-700"> · {T("some prices are missing", "بعض الأسعار ناقصة")}</span>}</>}</p>
          </Card>

          {editable && (
            <div className="flex flex-wrap gap-2">
              <Button variant="outline" onClick={save}>{T("Save and recalculate", "حفظ وإعادة الحساب")}</Button>
              {can("inbound-orders", "approve") && <Button onClick={() => go(async () => { await put(`/inbound-orders/${id}`, payload()); await post(`/inbound-orders/${id}/confirm`, {}); }, T("Confirmed: Finance and the store were told", "تم التأكيد وأُبلغت المالية والمخزن"))}>{T("Confirm the order", "تأكيد الطلبية")}</Button>}
              {can("inbound-orders", "approve") && (reject === null ? <Button variant="ghost" className="text-red-700" onClick={() => setReject("")}>{T("Not accepted", "رفض")}</Button>
                : <span className="flex gap-2"><Input placeholder={T("Why", "السبب")} value={reject} onChange={(e) => setReject(e.target.value)} /><Button variant="destructive" disabled={!reject.trim()} onClick={() => go(() => post(`/inbound-orders/${id}/reject`, { reason: reject }), T("Rejected", "تم الرفض"))}>{T("Reject", "رفض")}</Button></span>)}
            </div>
          )}

          {d.status === "Confirmed" && d.store_status === "Waiting" && can("inbound-orders", "store") && (
            <Card className="p-4 space-y-3 border-sky-300">
              <h2 className="font-semibold">{T("Store: what is in stock?", "المخزن: ما المتوفر؟")}</h2>
              <Button variant="outline" onClick={runCheck}>{T("Check stock", "فحص المخزون")}</Button>
              {check && (
                <>
                  <Table>
                    <TableHeader><TableRow><TableHead className={align}>{T("Item", "الصنف")}</TableHead><TableHead className={align}>{T("Needed", "المطلوب")}</TableHead><TableHead className={align}>{T("Free in stock", "المتوفر")}</TableHead><TableHead className={align}>{T("Short", "النقص")}</TableHead><TableHead className={align}>{T("Extra for stock (kg) and why", "زيادة للمخزون (كجم) وسببها")}</TableHead></TableRow></TableHeader>
                    <TableBody>{check.lines.map((l) => (
                      <TableRow key={l.item_id}>
                        <TableCell>{l.item_name}</TableCell><TableCell dir="ltr">{l.needed_kg}</TableCell><TableCell dir="ltr">{l.free_kg}</TableCell>
                        <TableCell dir="ltr" className={l.shortage_kg > 0 ? "text-red-700 font-bold" : "text-emerald-700"}>{l.shortage_kg}</TableCell>
                        <TableCell className="flex gap-1"><Input aria-label={`extra ${l.item_name}`} className="w-20" type="number" dir="ltr" value={extras[l.item_id]?.kg ?? ""} onChange={(e) => setExtras((s) => ({ ...s, [l.item_id]: { kg: e.target.value, reason: s[l.item_id]?.reason ?? "" } }))} />
                          <Input aria-label={`reason ${l.item_name}`} placeholder={T("why", "السبب")} value={extras[l.item_id]?.reason ?? ""} onChange={(e) => setExtras((s) => ({ ...s, [l.item_id]: { kg: s[l.item_id]?.kg ?? "", reason: e.target.value } }))} /></TableCell>
                      </TableRow>))}</TableBody>
                  </Table>
                  <Input placeholder={T("Note to purchasing and Finance", "ملاحظة للمشتريات والمالية")} value={note} onChange={(e) => setNote(e.target.value)} />
                  <Button onClick={() => go(() => post(`/inbound-orders/${id}/store-send`, { note, extras: Object.entries(extras).filter(([, v]) => Number(v.kg) > 0).map(([k, v]) => ({ item_id: Number(k), extra_kg: Number(v.kg), reason: v.reason })) }), T("Sent", "تم الإرسال"))}>
                    {check.lines.some((l) => l.shortage_kg > 0) || Object.values(extras).some((v) => Number(v.kg) > 0) ? T("Send the shortage to purchasing (Finance is told)", "إرسال النقص للمشتريات (وتُبلَّغ المالية)") : T("All in stock: reserve it", "متوفرة بالكامل: احجزها")}
                  </Button>
                </>
              )}
            </Card>
          )}
          {d.store_note && <p className="text-sm text-muted-foreground">{T("Store", "المخزن")}: {d.store_note}</p>}
          {d.email_body && <Card className="p-4"><p className="text-xs text-muted-foreground mb-1">{T("E-mail text", "نص البريد")}</p><p className="text-sm whitespace-pre-line">{d.email_body}</p></Card>}
        </div>
      </div>
    </div>
  );
}
