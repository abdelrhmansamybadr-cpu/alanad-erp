import { useState } from "react";
import { toast } from "sonner";
import { Plus } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "../../components/ui/dialog";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { StatusBadge, money } from "../../components/procurement/common";
import { FinanceNav, Reason, financeReasons } from "../../components/finance/common";

interface Receipt { id: number; number: string; date: string; amount: number; method: string; reference: string | null; status: string; created_by: number; customer_id: number | null; customer_name: string; unapplied_amount?: string | number }
interface Customer { id: number; name: string }
interface OpenInv { id: number; number: string; due_date: string; total: number; open_amount: number; free_amount: number; overdue_days: number }
interface Account { id: number; code: string; name_en: string; name_ar: string | null; type: string; is_postable: number | string; system_key: string | null }
const METHOD_AR: Record<string, string> = { bank_transfer: "تحويل بنكي", cheque: "شيك", cash: "نقداً" };
const NOT_MONEY = ["ar_customers", "inventory", "vat_input", "custody"];
type Draft = { customer_id: string; date: string; method: string; reference: string; due: string; bank: string; amount: string; alloc: Record<number, string>; advance?: boolean };

export function ReceiptList() {
  const { isRTL } = useI18n();
  const { me, can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const list = useApi<Receipt[]>("/ar-receipts");
  const customers = useApi<Customer[]>("/customers");
  const accounts = useApi<Account[]>("/gl-accounts?postable=1");
  const reasons = financeReasons(useApi<Reason[]>("/reject-reasons").data);
  const [dlg, setDlg] = useState<Draft | null>(null);
  const [rej, setRej] = useState<{ id: number; code: string; note: string } | null>(null);
  const [error, setError] = useState("");
  const open = useApi<OpenInv[]>(dlg?.customer_id ? `/finance-reports/customer-open?customer_id=${dlg.customer_id}` : null);
  const align = isRTL ? "text-right" : "text-left";
  const money_accounts = (accounts.data ?? []).filter((a) => a.type === "asset" && !NOT_MONEY.includes(a.system_key ?? ""));
  const allocTotal = Object.values(dlg?.alloc ?? {}).reduce((s, v) => s + (Number(v) || 0), 0);
  const byHand = allocTotal > 0;                                       // amounts typed per invoice; otherwise the oldest due invoices are settled first
  const owed = (open.data ?? []).reduce((s, i) => s + Math.max(0, i.free_amount), 0);
  const total = byHand ? allocTotal : Number(dlg?.amount) || 0;

  const run = async (fn: () => Promise<unknown>, ok: string) => {
    setError("");
    try { await fn(); toast.success(ok); await list.reload(); } catch (e: any) { setError(e.message); list.reload(); }
  };
  const fresh = (): Draft => ({ customer_id: "", date: new Date().toISOString().slice(0, 10), method: "bank_transfer", reference: "", due: "", bank: "", amount: "", alloc: {} });

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!dlg) return;
    const allocations = Object.entries(dlg.alloc).filter(([, v]) => Number(v) > 0).map(([id, v]) => ({ invoice_id: Number(id), amount: Number(v) }));
    setError("");
    try {
      const r = await post<Receipt>("/ar-receipts", {
        customer_id: Number(dlg.customer_id), date: dlg.date, method: dlg.method, reference: dlg.reference || undefined, cheque_due_date: dlg.method === "cheque" && dlg.due ? dlg.due : undefined, bank_account_id: dlg.bank ? Number(dlg.bank) : undefined,
        amount: Math.round(total * 100) / 100, allocations: byHand ? allocations : undefined, on_account: dlg.advance || undefined,
      });
      toast.success(r.status === "Posted" ? T("Receipt posted", "تم ترحيل سند القبض") : T("Receipt entered, waiting for approval", "تم إدخال سند القبض وبانتظار الاعتماد"));
      setDlg(null);
      list.reload();
    } catch (err: any) { setError(err.message); }
  };

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Customer receipts", "تحصيلات العملاء")}</h1>
          <p className="text-muted-foreground mt-1">{T("Money received from customers, settled against their invoices. Another person approves it before it reaches the accounts.", "المبالغ المحصلة من العملاء تُسوّى على فواتيرهم، ويعتمدها شخص آخر قبل أن تُرحَّل إلى الحسابات.")}</p>
        </div>
        {can("ar-receipts", "create") && <Button className="gap-2" onClick={() => setDlg(fresh())} data-testid="new-receipt"><Plus className="h-4 w-4" />{T("New receipt", "سند قبض جديد")}</Button>}
      </div>
      <ErrorBox message={list.error || error} />
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead className={align}>{T("Number", "الرقم")}</TableHead>
              <TableHead className={align}>{T("Customer", "العميل")}</TableHead>
              <TableHead className={align}>{T("Date", "التاريخ")}</TableHead>
              <TableHead className={align}>{T("Method", "الطريقة")}</TableHead>
              <TableHead className={align}>{T("Amount", "المبلغ")}</TableHead>
              <TableHead className={align}>{T("Status", "الحالة")}</TableHead>
              <TableHead />
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.data?.map((p) => (
              <TableRow key={p.id}>
                <TableCell className="font-mono">{p.number}</TableCell>
                <TableCell>{p.customer_name}</TableCell>
                <TableCell dir="ltr" className="text-sm">{p.date}</TableCell>
                <TableCell className="text-sm">{isRTL ? METHOD_AR[p.method] ?? p.method : p.method.replace("_", " ")}{p.reference ? ` · ${p.reference}` : ""}</TableCell>
                <TableCell dir="ltr" className="font-mono text-sm">{money(p.amount)}{Number(p.unapplied_amount) > 0.004 && <span className="block text-xs text-amber-700">{T("not applied", "غير مخصص")} {money(Number(p.unapplied_amount))}</span>}</TableCell>
                <TableCell><StatusBadge status={p.status} isRTL={isRTL} /></TableCell>
                <TableCell className="whitespace-nowrap">
                  {p.status === "Pending" && p.created_by !== me?.id && can("ar-receipts", "approve") && (
                    <>
                      <Button size="sm" onClick={() => run(() => post(`/ar-receipts/${p.id}/decide`, { action: "approve" }), T("Approved and posted", "تم الاعتماد والترحيل"))}>{T("Approve", "اعتماد")}</Button>{" "}
                      <Button size="sm" variant="outline" onClick={() => setRej({ id: p.id, code: reasons[0]?.code ?? "", note: "" })}>{T("Reject", "رفض")}</Button>
                    </>
                  )}
                  {p.status === "Pending" && p.created_by === me?.id && <span className="text-xs text-muted-foreground">{T("waiting for another person", "بانتظار شخص آخر")}</span>}
                </TableCell>
              </TableRow>
            ))}
            {list.data && list.data.length === 0 && <TableRow><TableCell colSpan={7} className="text-center text-muted-foreground">{T("No receipts yet", "لا توجد سندات قبض")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>

      <Dialog open={!!dlg} onOpenChange={(o) => !o && setDlg(null)}>
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
          <form onSubmit={create} className="space-y-4">
            <DialogHeader><DialogTitle>{T("New customer receipt", "سند قبض جديد")}</DialogTitle></DialogHeader>
            <ErrorBox message={error} />
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <Field id="rc_cust" label={T("Customer", "العميل")} className="sm:col-span-2">
                <select id="rc_cust" className={selectClass} required value={dlg?.customer_id ?? ""} onChange={(e) => setDlg((s) => s && { ...s, customer_id: e.target.value, alloc: {}, amount: "" })}>
                  <option value="">{T("Choose…", "اختر…")}</option>
                  {customers.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                </select>
              </Field>
              <Field id="rc_date" label={T("Date received", "تاريخ التحصيل")}><Input id="rc_date" type="date" required value={dlg?.date ?? ""} max={new Date().toISOString().slice(0, 10)} onChange={(e) => setDlg((s) => s && { ...s, date: e.target.value })} /></Field>
              <Field id="rc_method" label={T("Method", "الطريقة")}>
                <select id="rc_method" className={selectClass} value={dlg?.method ?? ""} onChange={(e) => setDlg((s) => s && { ...s, method: e.target.value, bank: "" })}>
                  <option value="bank_transfer">{T("Bank transfer", "تحويل بنكي")}</option><option value="cheque">{T("Cheque", "شيك")}</option><option value="cash">{T("Cash", "نقداً")}</option>
                </select>
              </Field>
              <Field id="rc_bank" label={T("Into account", "إلى حساب")}>
                <select id="rc_bank" className={selectClass} value={dlg?.bank ?? ""} onChange={(e) => setDlg((s) => s && { ...s, bank: e.target.value })}>
                  <option value="">{dlg?.method === "cash" ? T("Cash on hand (default)", "النقدية بالصندوق (افتراضي)") : T("Main bank (default)", "البنك الرئيسي (افتراضي)")}</option>
                  {money_accounts.map((a) => <option key={a.id} value={a.id}>{a.code} · {nm(isRTL, a.name_en, a.name_ar)}</option>)}
                </select>
              </Field>
              <Field id="rc_ref" label={dlg?.method === "cheque" ? T("Cheque number", "رقم الشيك") : T("Reference", "المرجع")}><Input id="rc_ref" dir="ltr" required={dlg?.method === "cheque"} value={dlg?.reference ?? ""} onChange={(e) => setDlg((s) => s && { ...s, reference: e.target.value })} /></Field>
              {dlg?.method === "cheque" && <Field id="rc_due" label={T("Cheque date (when it can be cashed)", "تاريخ استحقاق الشيك")}><Input id="rc_due" type="date" value={dlg.due} onChange={(e) => setDlg((s) => s && { ...s, due: e.target.value })} /></Field>}
            </div>
            {dlg?.customer_id && (
              <div className="space-y-2">
                <Field id="rc_amount" label={T("Amount received (settles the oldest due invoices first)", "المبلغ المحصّل (يُسوّى على الأقدم استحقاقاً أولاً)")}>
                  <Input id="rc_amount" type="number" step="0.01" min="0" max={owed} dir="ltr" disabled={byHand} value={byHand ? allocTotal.toFixed(2) : dlg.amount} onChange={(e) => setDlg((s) => s && { ...s, amount: e.target.value })} />
                </Field>
                <p className="text-sm font-medium">{T("…or type the amount for each invoice:", "…أو اكتب المبلغ لكل فاتورة:")}</p>
                {(open.data ?? []).filter((i) => i.free_amount > 0.004).map((i) => (
                  <div key={i.id} className="flex items-center gap-3 text-sm">
                    <span className="flex-1" dir="ltr">{i.number} · {T("due", "تستحق")} {i.due_date}{i.overdue_days > 0 ? ` ⚠ ${i.overdue_days}d` : ""}</span>
                    <span className="text-muted-foreground" dir="ltr">{T("open", "مفتوح")} {i.free_amount.toFixed(2)}</span>
                    <Input aria-label={`receive ${i.number}`} className="w-32" type="number" step="0.01" min="0" max={i.free_amount} dir="ltr" value={dlg.alloc[i.id] ?? ""} onChange={(e) => setDlg((s) => s && { ...s, alloc: { ...s.alloc, [i.id]: e.target.value } })} />
                  </div>
                ))}
                {open.data && owed <= 0.004 && <p className="text-sm text-muted-foreground">{T("This customer has no open invoices.", "لا توجد فواتير مفتوحة لهذا العميل.")}</p>}
                <p className="text-sm text-end" dir="ltr">{T("Customer owes", "على العميل")}: {owed.toFixed(2)} · {T("Receipt", "السند")}: <b>{total.toFixed(2)}</b> SAR</p>
              </div>
            )}
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={!!dlg?.advance} onChange={(e) => setDlg((s) => s && { ...s, advance: e.target.checked })} />{T("Advance / on account: keep what is not applied to invoices on the customer's account", "دفعة مقدمة / تحت الحساب: يبقى غير المخصص على حساب العميل")}</label>
            <DialogFooter><Button type="submit" disabled={total <= 0 || (!dlg?.advance && total > owed + 0.004)}>{T("Enter receipt", "إدخال السند")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={!!rej} onOpenChange={(o) => !o && setRej(null)}>
        <DialogContent>
          <form onSubmit={(e) => { e.preventDefault(); run(() => post(`/ar-receipts/${rej!.id}/decide`, { action: "reject", reason_code: rej!.code, note: rej!.note || undefined }), T("Rejected", "تم الرفض")); setRej(null); }} className="space-y-4">
            <DialogHeader><DialogTitle>{T("Reject the receipt", "رفض سند القبض")}</DialogTitle></DialogHeader>
            <Field id="rr_code" label={T("Reason", "السبب")}>
              <select id="rr_code" className={selectClass} required value={rej?.code ?? ""} onChange={(e) => setRej((s) => s && { ...s, code: e.target.value })}>
                {reasons.map((r) => <option key={r.code} value={r.code}>{nm(isRTL, r.name_en, r.name_ar)}</option>)}
              </select>
            </Field>
            <Field id="rr_note" label={T("Note", "ملاحظة")}><Input id="rr_note" value={rej?.note ?? ""} onChange={(e) => setRej((s) => s && { ...s, note: e.target.value })} /></Field>
            <DialogFooter><Button type="submit">{T("Reject", "رفض")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
