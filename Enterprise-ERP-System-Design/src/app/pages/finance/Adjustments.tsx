import { useState } from "react";
import { toast } from "sonner";
import { Card } from "../../components/ui/card";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { Tabs, TabsList, TabsTrigger, TabsContent } from "../../components/ui/tabs";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass } from "../../components/inventory/common";
import { StatusBadge } from "../../components/procurement/common";
import { FinanceNav, DecideButtons, TreasuryAccount, Invoice, num } from "../../components/finance/common";

interface Doc { id: number; number: string; status: string; created_by: number; amount?: number; total?: number; reason: string; customer_id?: number; customer_name?: string; supplier_id?: number; invoice_id?: number; date?: string; created_at: string }
interface Cust { id: number; name: string }
interface SalesInv { id: number; number: string; customer_name: string; total: number }

/** customer refunds, bad-debt write-offs and supplier debit notes: entered by one person, approved by another */
export function Adjustments() {
  const { isRTL } = useI18n();
  const { me, can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const refunds = useApi<Doc[]>("/ar-refunds");
  const offs = useApi<Doc[]>("/ar-write-offs");
  const debits = useApi<Doc[]>("/ap-debit-notes");
  const customers = useApi<Cust[]>("/customers");
  const banks = useApi<TreasuryAccount[]>("/treasury/accounts");
  const sinv = useApi<SalesInv[]>("/sales-invoices");
  const pinv = useApi<Invoice[]>("/ap-invoices?status=Approved");
  const [f, setF] = useState<Record<string, string>>({});
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const reload = () => { refunds.reload(); offs.reload(); debits.reload(); };
  const send = async (path: string, body: object) => {
    setError("");
    try { await post(path, body); toast.success(T("Entered, waiting for approval", "تم الإدخال وبانتظار الاعتماد")); setF({}); reload(); } catch (e: any) { setError(e.message); }
  };
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF((s) => ({ ...s, [k]: e.target.value }));
  const list = (rows: Doc[] | null, path: string, res: string, who: (d: Doc) => string) => (
    <Card className="p-6 overflow-x-auto">
      <Table>
        <TableHeader><TableRow>
          <TableHead className={align}>{T("Number", "الرقم")}</TableHead><TableHead className={align}>{T("For", "الطرف")}</TableHead><TableHead className={align}>{T("Why", "السبب")}</TableHead>
          <TableHead className={align}>{T("Amount", "المبلغ")}</TableHead><TableHead className={align}>{T("Status", "الحالة")}</TableHead><TableHead />
        </TableRow></TableHeader>
        <TableBody>
          {rows?.map((d) => (
            <TableRow key={d.id}>
              <TableCell className="font-mono">{d.number}</TableCell><TableCell>{who(d)}</TableCell><TableCell className="text-sm">{d.reason}</TableCell>
              <TableCell dir="ltr" className="font-mono">{num(d.total ?? d.amount)}</TableCell><TableCell><StatusBadge status={d.status} isRTL={isRTL} /></TableCell>
              <TableCell className="whitespace-nowrap">{d.status === "Pending" && can(res, "approve") && d.created_by !== me?.id && <DecideButtons path={`${path}/${d.id}/decide`} isRTL={isRTL} onDone={reload} />}</TableCell>
            </TableRow>
          ))}
          {rows && rows.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{T("None yet", "لا يوجد")}</TableCell></TableRow>}
        </TableBody>
      </Table>
    </Card>
  );
  const custName = (id?: number) => customers.data?.find((c) => c.id === id)?.name ?? "";

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Refunds and adjustments", "المردودات والتسويات")}</h1>
        <p className="text-muted-foreground mt-1">{T("Pay back a customer's credit, write off a debt that cannot be collected, or claim from a supplier (goods returned, short weight, quality). Another person approves each one.", "رد رصيد دائن لعميل، أو إعدام دين لا يمكن تحصيله، أو مطالبة مورد (مرتجع، نقص وزن، جودة). يعتمد كل منها شخص آخر.")}</p>
      </div>
      <ErrorBox message={error} />
      <Tabs defaultValue="refunds" onValueChange={() => setF({})}>
        <TabsList>
          <TabsTrigger value="refunds">{T("Customer refunds", "رد مبالغ للعملاء")}</TabsTrigger>
          <TabsTrigger value="offs">{T("Bad-debt write-offs", "إعدام الديون")}</TabsTrigger>
          <TabsTrigger value="debits">{T("Supplier debit notes", "إشعارات مدينة للموردين")}</TabsTrigger>
        </TabsList>
        <TabsContent value="refunds" className="space-y-4">
          {can("ar-refunds", "create") && (
            <Card className="p-4 grid grid-cols-1 sm:grid-cols-5 gap-3 items-end">
              <Field id="rf_c" label={T("Customer", "العميل")}><select id="rf_c" className={selectClass} value={f.c ?? ""} onChange={set("c")}><option value="">…</option>{customers.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
              <Field id="rf_a" label={T("Amount", "المبلغ")}><Input id="rf_a" type="number" step="0.01" dir="ltr" value={f.a ?? ""} onChange={set("a")} /></Field>
              <Field id="rf_b" label={T("From", "من")}><select id="rf_b" className={selectClass} value={f.b ?? ""} onChange={set("b")}><option value="">…</option>{banks.data?.filter((x) => x.is_active).map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</select></Field>
              <Field id="rf_r" label={T("Why", "السبب")}><Input id="rf_r" value={f.r ?? ""} onChange={set("r")} /></Field>
              <Button disabled={!f.c || !f.a || !f.b || !f.r} onClick={() => send("/ar-refunds", { customer_id: Number(f.c), amount: Number(f.a), account_id: Number(f.b), reason: f.r })}>{T("Enter refund", "إدخال الرد")}</Button>
            </Card>
          )}
          {list(refunds.data, "/ar-refunds", "ar-refunds", (d) => custName(d.customer_id))}
        </TabsContent>
        <TabsContent value="offs" className="space-y-4">
          {can("ar-write-offs", "create") && (
            <Card className="p-4 grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
              <Field id="wo_i" label={T("Sales invoice", "فاتورة المبيعات")}><select id="wo_i" className={selectClass} value={f.i ?? ""} onChange={set("i")}><option value="">…</option>{sinv.data?.map((x) => <option key={x.id} value={x.id}>{x.number} · {x.customer_name}</option>)}</select></Field>
              <Field id="wo_a" label={T("Amount", "المبلغ")}><Input id="wo_a" type="number" step="0.01" dir="ltr" value={f.a ?? ""} onChange={set("a")} /></Field>
              <Field id="wo_r" label={T("Why it cannot be collected", "سبب تعذر التحصيل")}><Input id="wo_r" value={f.r ?? ""} onChange={set("r")} /></Field>
              <Button disabled={!f.i || !f.a || !f.r} onClick={() => send("/ar-write-offs", { invoice_id: Number(f.i), amount: Number(f.a), reason: f.r })}>{T("Enter write-off", "إدخال الإعدام")}</Button>
            </Card>
          )}
          {list(offs.data, "/ar-write-offs", "ar-write-offs", (d) => d.customer_name ?? "")}
        </TabsContent>
        <TabsContent value="debits" className="space-y-4">
          {can("ap-debit-notes", "create") && (
            <Card className="p-4 grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
              <Field id="dn_i" label={T("Supplier invoice", "فاتورة المورد")}><select id="dn_i" className={selectClass} value={f.i ?? ""} onChange={set("i")}><option value="">…</option>{pinv.data?.filter((x) => x.open_amount > 0.004).map((x) => <option key={x.id} value={x.id}>{x.number} · {x.supplier_name} · {num(x.open_amount)}</option>)}</select></Field>
              <Field id="dn_a" label={T("Amount before VAT", "المبلغ قبل الضريبة")}><Input id="dn_a" type="number" step="0.01" dir="ltr" value={f.a ?? ""} onChange={set("a")} /></Field>
              <Field id="dn_r" label={T("Why", "السبب")}><Input id="dn_r" placeholder={T("goods returned, short weight…", "مرتجع، نقص وزن…")} value={f.r ?? ""} onChange={set("r")} /></Field>
              <Button disabled={!f.i || !f.a || !f.r} onClick={() => send("/ap-debit-notes", { invoice_id: Number(f.i), amount: Number(f.a), reason: f.r })}>{T("Enter debit note", "إدخال الإشعار")}</Button>
            </Card>
          )}
          {list(debits.data, "/ap-debit-notes", "ap-debit-notes", (d) => pinv.data?.find((x) => x.supplier_id === d.supplier_id)?.supplier_name ?? `#${d.supplier_id}`)}
        </TabsContent>
      </Tabs>
    </div>
  );
}
