import { useState } from "react";
import { toast } from "sonner";
import { Plus } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Tabs, TabsList, TabsTrigger, TabsContent } from "../../components/ui/tabs";
import { useI18n } from "../../context/I18nContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { FinanceNav, GlAccount, num, today } from "../../components/finance/common";

const NOT_HERE = ["ar_customers", "ap", "opening_equity"];

/** go-live: account balances, and the unpaid customer / supplier invoices from the old system as open items */
export function OpeningBalances() {
  const { isRTL } = useI18n();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const gl = useApi<GlAccount[]>("/gl-accounts?postable=1");
  const customers = useApi<{ id: number; name: string }[]>("/customers");
  const suppliers = useApi<{ id: number; name: string }[]>("/suppliers");
  const [date, setDate] = useState(today());
  const [rows, setRows] = useState<{ account_id: string; debit: string; credit: string }[]>([{ account_id: "", debit: "", credit: "" }]);
  const [p, setP] = useState<Record<string, string>>({});
  const [error, setError] = useState("");
  const accts = (gl.data ?? []).filter((a) => !NOT_HERE.includes(a.system_key ?? ""));
  const dr = rows.reduce((s, r) => s + (Number(r.debit) || 0), 0), cr = rows.reduce((s, r) => s + (Number(r.credit) || 0), 0);
  const go = async (path: string, body: object, done: () => void) => {
    setError("");
    try { await post(path, body); toast.success(T("Saved and posted", "تم الحفظ والترحيل")); done(); } catch (e: any) { setError(e.message); }
  };
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setP((s) => ({ ...s, [k]: e.target.value }));
  const party = (kind: "customers" | "suppliers", list: { id: number; name: string }[] | null) => (
    <Card className="p-6 grid grid-cols-1 sm:grid-cols-5 gap-3 items-end">
      <Field id={`ob_${kind}`} label={kind === "customers" ? T("Customer", "العميل") : T("Supplier", "المورد")}><select id={`ob_${kind}`} className={selectClass} value={p.party ?? ""} onChange={set("party")}><option value="">…</option>{list?.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</select></Field>
      <Field id="ob_no" label={T("Old invoice number", "رقم الفاتورة القديم")}><Input id="ob_no" dir="ltr" value={p.no ?? ""} onChange={set("no")} /></Field>
      <Field id="ob_amt" label={T("Still unpaid (SAR)", "المتبقي غير مسدد (ريال)")}><Input id="ob_amt" type="number" step="0.01" dir="ltr" value={p.amt ?? ""} onChange={set("amt")} /></Field>
      <Field id="ob_due" label={T("Due date", "تاريخ الاستحقاق")}><Input id="ob_due" type="date" value={p.due ?? ""} onChange={set("due")} /></Field>
      <Button disabled={!p.party || !p.no || !p.amt} onClick={() => go(`/opening-balances/${kind}`, { date, [kind === "customers" ? "customer_id" : "supplier_id"]: Number(p.party), number: p.no, amount: Number(p.amt), due_date: p.due || undefined }, () => setP({}))}>{T("Add", "إضافة")}</Button>
    </Card>
  );

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Opening balances", "الأرصدة الافتتاحية")}</h1>
          <p className="text-muted-foreground mt-1">{T("The balances on the day the system starts. Customers and suppliers are entered invoice by invoice, so receipts and payments can settle them later. What does not balance goes to \"opening balance equity\".", "الأرصدة في يوم بدء النظام. يُدخل العملاء والموردون فاتورة بفاتورة حتى تُسدَّد لاحقاً بالتحصيل والسداد، وما لا يتوازن يذهب إلى \"أرصدة افتتاحية\".")}</p>
        </div>
        <Field id="ob_date" label={T("Go-live date", "تاريخ البدء")} className="w-48"><Input id="ob_date" type="date" value={date} onChange={(e) => setDate(e.target.value)} /></Field>
      </div>
      <ErrorBox message={error} />
      <Tabs defaultValue="accounts" onValueChange={() => setP({})}>
        <TabsList><TabsTrigger value="accounts">{T("Accounts", "الحسابات")}</TabsTrigger><TabsTrigger value="customers">{T("Customers", "العملاء")}</TabsTrigger><TabsTrigger value="suppliers">{T("Suppliers", "الموردون")}</TabsTrigger></TabsList>
        <TabsContent value="accounts">
          <Card className="p-6 space-y-3">
            {rows.map((r, i) => (
              <div key={i} className="grid grid-cols-12 gap-2">
                <select aria-label={`account ${i + 1}`} className={`${selectClass} col-span-6`} value={r.account_id} onChange={(e) => setRows((s) => s.map((x, j) => (j === i ? { ...x, account_id: e.target.value } : x)))}><option value="">{T("Account…", "الحساب…")}</option>{accts.map((a) => <option key={a.id} value={a.id}>{a.code} · {nm(isRTL, a.name_en, a.name_ar)}</option>)}</select>
                <Input aria-label={`debit ${i + 1}`} className="col-span-3" type="number" step="0.01" dir="ltr" placeholder={T("Debit", "مدين")} value={r.debit} onChange={(e) => setRows((s) => s.map((x, j) => (j === i ? { ...x, debit: e.target.value } : x)))} />
                <Input aria-label={`credit ${i + 1}`} className="col-span-3" type="number" step="0.01" dir="ltr" placeholder={T("Credit", "دائن")} value={r.credit} onChange={(e) => setRows((s) => s.map((x, j) => (j === i ? { ...x, credit: e.target.value } : x)))} />
              </div>
            ))}
            <div className="flex justify-between items-center">
              <Button variant="outline" size="sm" onClick={() => setRows((s) => [...s, { account_id: "", debit: "", credit: "" }])}><Plus className="h-4 w-4" /></Button>
              <span className="text-sm" dir="ltr">{num(dr)} / {num(cr)} · {T("to opening equity", "إلى الأرصدة الافتتاحية")}: {num(dr - cr)}</span>
              <Button disabled={!rows.some((r) => r.account_id && (Number(r.debit) || Number(r.credit)))} onClick={() => go("/opening-balances/accounts", { date, lines: rows.filter((r) => r.account_id).map((r) => ({ account_id: Number(r.account_id), debit: Number(r.debit) || 0, credit: Number(r.credit) || 0 })) }, () => setRows([{ account_id: "", debit: "", credit: "" }]))}>{T("Post", "ترحيل")}</Button>
            </div>
          </Card>
        </TabsContent>
        <TabsContent value="customers">{party("customers", customers.data)}</TabsContent>
        <TabsContent value="suppliers">{party("suppliers", suppliers.data)}</TabsContent>
      </Tabs>
    </div>
  );
}
