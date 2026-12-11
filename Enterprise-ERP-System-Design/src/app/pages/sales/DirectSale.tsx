import { useState } from "react";
import { toast } from "sonner";
import { Plus, Trash2 } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { SalesNav } from "../../components/sales/SalesNav";

interface Sale { id: number; number: string; customer_name: string; invoice_type: string; issued_at: string; total: number; margin: number; lines: { item_name: string; grade: string; kg: number; price_per_kg: number }[] }
type Line = { item_id: string; grade: string; kg: string; price: string };
const GRADES: [string, string, string][] = [["A", "High", "عالية"], ["B", "Second", "درجة ثانية"], ["C", "Low", "منخفضة"]];
const n2 = (v: number) => v.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** a buyer at the warehouse takes goods now: out of the store at once, paid now, ZATCA invoice */
export function DirectSale() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const sales = useApi<Sale[]>("/direct-sales");
  const items = useApi<{ id: number; name: string; name_ar: string | null }[]>("/items");
  const customers = useApi<{ id: number; name: string }[]>("/customers");
  const accts = useApi<{ id: number; name: string; kind: string; is_active: boolean }[]>("/treasury/accounts");
  const [who, setWho] = useState({ customer_id: "", name: "", vat: "", account: "" });
  const [lines, setLines] = useState<Line[]>([{ item_id: "", grade: "B", kg: "", price: "" }]);
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const sub = lines.reduce((s, l) => s + (Number(l.kg) || 0) * (Number(l.price) || 0), 0);
  const setL = (i: number, k: keyof Line, v: string) => setLines((s) => s.map((l, j) => (j === i ? { ...l, [k]: v } : l)));
  const sell = async () => {
    setError("");
    try {
      const r = await post<Sale>("/direct-sales", { customer_id: who.customer_id ? Number(who.customer_id) : undefined, customer_name: who.name || undefined, customer_vat: who.vat || undefined, account_id: Number(who.account),
        lines: lines.filter((l) => l.item_id).map((l) => ({ item_id: Number(l.item_id), grade: l.grade, kg: Number(l.kg), price_per_kg: l.price ? Number(l.price) : undefined })) });
      toast.success(`${T("Sold", "تم البيع")}: ${r.number} · ${n2(r.total)} SAR`);
      setLines([{ item_id: "", grade: "B", kg: "", price: "" }]); setWho({ ...who, customer_id: "", name: "", vat: "" }); sales.reload();
    } catch (e: any) { setError(e.message); }
  };

  return (
    <div className="space-y-6">
      <SalesNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Direct sale", "البيع المباشر")}</h1>
        <p className="text-muted-foreground mt-1">{T("A buyer who comes to the warehouse (for example 50 kg of second-grade apples): the goods leave the store now, the money is received now, and the tax invoice is issued.", "مشترٍ يحضر للمستودع (مثلاً 50 كجم تفاح درجة ثانية): تخرج البضاعة من المخزن فوراً، ويُستلم المبلغ فوراً، وتصدر الفاتورة الضريبية.")}</p>
      </div>
      <ErrorBox message={sales.error || error} />
      {can("direct-sales", "create") && (
        <Card className="p-5 space-y-3">
          <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
            <Field id="ds_c" label={T("Known customer (optional)", "عميل مسجّل (اختياري)")}><select id="ds_c" className={selectClass} value={who.customer_id} onChange={(e) => setWho({ ...who, customer_id: e.target.value })}><option value="">—</option>{customers.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
            {!who.customer_id && <Field id="ds_n" label={T("Buyer's name", "اسم المشتري")}><Input id="ds_n" value={who.name} onChange={(e) => setWho({ ...who, name: e.target.value })} /></Field>}
            <Field id="ds_v" label={T("Buyer's VAT no. (optional)", "الرقم الضريبي للمشتري (اختياري)")}><Input id="ds_v" dir="ltr" value={who.vat} onChange={(e) => setWho({ ...who, vat: e.target.value })} /></Field>
            <Field id="ds_a" label={T("Money received in", "استُلم المبلغ في")}><select id="ds_a" className={selectClass} value={who.account} onChange={(e) => setWho({ ...who, account: e.target.value })}><option value="">…</option>{accts.data?.filter((a) => a.is_active && a.kind !== "petty").map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select></Field>
          </div>
          {lines.map((l, i) => (
            <div key={i} className="grid grid-cols-12 gap-2">
              <select aria-label={`item ${i + 1}`} className={`${selectClass} col-span-4`} value={l.item_id} onChange={(e) => setL(i, "item_id", e.target.value)}><option value="">{T("Item…", "الصنف…")}</option>{items.data?.map((it) => <option key={it.id} value={it.id}>{nm(isRTL, it.name, it.name_ar)}</option>)}</select>
              <select aria-label={`grade ${i + 1}`} className={`${selectClass} col-span-2`} value={l.grade} onChange={(e) => setL(i, "grade", e.target.value)}>{GRADES.map(([g, en, ar]) => <option key={g} value={g}>{T(en, ar)}</option>)}</select>
              <Input aria-label={`kg ${i + 1}`} className="col-span-2" type="number" inputMode="decimal" dir="ltr" placeholder="kg" value={l.kg} onChange={(e) => setL(i, "kg", e.target.value)} />
              <Input aria-label={`price ${i + 1}`} className="col-span-3" type="number" inputMode="decimal" step="0.01" dir="ltr" placeholder={T("price/kg (empty = price list)", "السعر/كجم (فارغ = قائمة الأسعار)")} value={l.price} onChange={(e) => setL(i, "price", e.target.value)} />
              <Button size="icon" variant="ghost" aria-label="remove" className="col-span-1" onClick={() => setLines((s) => s.filter((_, j) => j !== i))}><Trash2 className="h-4 w-4" /></Button>
            </div>
          ))}
          <div className="flex flex-wrap justify-between items-center gap-2">
            <Button variant="outline" size="sm" onClick={() => setLines((s) => [...s, { item_id: "", grade: "B", kg: "", price: "" }])}><Plus className="h-4 w-4" /></Button>
            <span className="text-sm" dir="ltr">{T("before VAT", "قبل الضريبة")}: <b>{n2(sub)}</b></span>
            <Button disabled={!who.account || (!who.customer_id && !who.name.trim()) || !lines.some((l) => l.item_id && Number(l.kg) > 0)} onClick={sell}>{T("Sell and issue the invoice", "بيع وإصدار الفاتورة")}</Button>
          </div>
        </Card>
      )}
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow><TableHead className={align}>{T("Invoice", "الفاتورة")}</TableHead><TableHead className={align}>{T("Buyer", "المشتري")}</TableHead><TableHead className={align}>{T("What", "الأصناف")}</TableHead><TableHead className={align}>{T("Total", "الإجمالي")}</TableHead>{can("client-overview", "view") && <TableHead className={align}>{T("Margin", "الربح")}</TableHead>}<TableHead className={align}>{T("When", "الوقت")}</TableHead></TableRow></TableHeader>
          <TableBody>
            {sales.data?.map((s) => (
              <TableRow key={s.id}>
                <TableCell className="font-mono">{s.number}</TableCell><TableCell>{s.customer_name}</TableCell>
                <TableCell className="text-sm">{s.lines.map((l) => `${l.item_name} ${l.grade} ${l.kg} kg × ${l.price_per_kg}`).join(" · ")}</TableCell>
                <TableCell dir="ltr" className="font-mono">{n2(s.total)}</TableCell>{can("client-overview", "view") && <TableCell dir="ltr" className="font-mono">{n2(s.margin)}</TableCell>}<TableCell dir="ltr" className="text-sm">{s.issued_at}</TableCell>
              </TableRow>
            ))}
            {sales.data && sales.data.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{T("No direct sales yet", "لا مبيعات مباشرة بعد")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>
    </div>
  );
}
