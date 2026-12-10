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
import { StatusBadge } from "../../components/procurement/common";
import { FinanceNav, DecideButtons, num, today } from "../../components/finance/common";
import { useAccess } from "../../access";

interface Float { id: number; name: string; custodian_user_id: number | null; float_limit: number; balance: number; free: number }
interface Expense { id: number; number: string; date: string; description: string; amount: number; vat_amount: number; total: number; receipt_ref: string | null; status: string; created_by: number; account_name: string; expense_code: string; expense_name: string; expense_name_ar: string | null }
interface ExpAcct { id: number; code: string; name_en: string; name_ar: string | null }

export function PettyCash() {
  const { isRTL } = useI18n();
  const { me, can } = useAuth();
  const { canOpen } = useAccess();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const fin = can("petty-cash", "approve") || can("treasury", "approve");
  const floats = useApi<Float[]>("/petty-cash/accounts");
  const list = useApi<Expense[]>("/petty-cash");
  const accts = useApi<ExpAcct[]>("/petty-cash/expense-accounts");
  const [dlg, setDlg] = useState<Record<string, string> | null>(null);
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const mine = (floats.data ?? []).filter((f) => fin || f.custodian_user_id === me?.id);
  const chosen = mine.find((f) => String(f.id) === dlg?.account_id);
  const total = (Number(dlg?.amount) || 0) + (Number(dlg?.vat) || 0);
  const reload = () => { list.reload(); floats.reload(); };

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!dlg) return;
    setError("");
    try {
      const r = await post<Expense>("/petty-cash", { account_id: Number(dlg.account_id), date: dlg.date, description: dlg.description, expense_account_id: Number(dlg.expense_account_id), amount: Number(dlg.amount), vat_amount: dlg.vat ? Number(dlg.vat) : undefined, receipt_ref: dlg.receipt_ref || undefined });
      toast.success(r.status === "Posted" ? T("Expense posted", "تم ترحيل المصروف") : T("Expense recorded, waiting for Finance", "تم تسجيل المصروف وبانتظار المالية"));
      setDlg(null); reload();
    } catch (err: any) { setError(err.message); }
  };

  return (
    <div className="space-y-6">
      {canOpen("/accounting") && <FinanceNav />}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Petty cash", "العهدة النثرية")}</h1>
          <p className="text-muted-foreground mt-1">{T("Small expenses paid from a cash float, with the receipt number. Finance approves them and tops the float up from the bank.", "المصروفات الصغيرة من العهدة النقدية مع رقم الإيصال. تعتمدها المالية وتعيد تغذية العهدة من البنك.")}</p>
        </div>
        {mine.length > 0 && <Button className="gap-2" onClick={() => setDlg({ account_id: String(mine[0].id), date: today(), description: "", expense_account_id: String(accts.data?.find((a) => a.code === "5700")?.id ?? ""), amount: "", vat: "", receipt_ref: "" })}><Plus className="h-4 w-4" />{T("New expense", "مصروف جديد")}</Button>}
      </div>
      <ErrorBox message={list.error || floats.error || error} />
      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        {mine.map((f) => (
          <Card key={f.id} className="p-5">
            <p className="font-semibold">{f.name}</p>
            <p className="text-2xl font-bold mt-2" dir="ltr">{num(f.balance)} <span className="text-sm font-normal">SAR</span></p>
            <p className="text-xs text-muted-foreground">{T("free after waiting expenses", "المتاح بعد المصروفات المعلقة")}: <span dir="ltr">{num(f.free)}</span>{f.float_limit > 0 ? ` · ${T("limit", "الحد")} ${num(f.float_limit)}` : ""}</p>
          </Card>
        ))}
        {floats.data && mine.length === 0 && <p className="text-sm text-muted-foreground">{T("You do not hold a petty-cash float.", "لا توجد عهدة نثرية باسمك.")}</p>}
      </div>
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Number", "الرقم")}</TableHead><TableHead className={align}>{T("Date", "التاريخ")}</TableHead>
            <TableHead className={align}>{T("What", "البيان")}</TableHead><TableHead className={align}>{T("Account", "الحساب")}</TableHead>
            <TableHead className={align}>{T("Total", "الإجمالي")}</TableHead><TableHead className={align}>{T("Status", "الحالة")}</TableHead><TableHead />
          </TableRow></TableHeader>
          <TableBody>
            {list.data?.map((p) => (
              <TableRow key={p.id}>
                <TableCell className="font-mono">{p.number}</TableCell>
                <TableCell dir="ltr" className="text-sm">{p.date}</TableCell>
                <TableCell className="text-sm">{p.description}{p.receipt_ref ? ` · ${p.receipt_ref}` : ""}</TableCell>
                <TableCell className="text-sm">{p.expense_code} · {nm(isRTL, p.expense_name, p.expense_name_ar)}</TableCell>
                <TableCell dir="ltr" className="font-mono">{num(p.total)}{p.vat_amount > 0 ? <span className="text-xs text-muted-foreground"> ({T("VAT", "ضريبة")} {num(p.vat_amount)})</span> : null}</TableCell>
                <TableCell><StatusBadge status={p.status} isRTL={isRTL} /></TableCell>
                <TableCell className="whitespace-nowrap">{p.status === "Pending" && fin && p.created_by !== me?.id && <DecideButtons path={`/petty-cash/${p.id}/decide`} isRTL={isRTL} onDone={reload} />}</TableCell>
              </TableRow>
            ))}
            {list.data && list.data.length === 0 && <TableRow><TableCell colSpan={7} className="text-center text-muted-foreground">{T("No expenses", "لا توجد مصروفات")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>

      <Dialog open={!!dlg} onOpenChange={(o) => !o && setDlg(null)}>
        <DialogContent>
          <form className="space-y-3" onSubmit={create}>
            <DialogHeader><DialogTitle>{T("New petty-cash expense", "مصروف نثري جديد")}</DialogTitle></DialogHeader>
            <ErrorBox message={error} />
            {mine.length > 1 && (
              <Field id="pc_acct" label={T("Float", "العهدة")}>
                <select id="pc_acct" className={selectClass} value={dlg?.account_id ?? ""} onChange={(e) => setDlg((s) => s && { ...s, account_id: e.target.value })}>{mine.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}</select>
              </Field>
            )}
            <Field id="pc_desc" label={T("What was bought", "ما الذي تم شراؤه")}><Input id="pc_desc" required value={dlg?.description ?? ""} onChange={(e) => setDlg((s) => s && { ...s, description: e.target.value })} /></Field>
            <Field id="pc_exp" label={T("Expense account", "حساب المصروف")}>
              <select id="pc_exp" className={selectClass} required value={dlg?.expense_account_id ?? ""} onChange={(e) => setDlg((s) => s && { ...s, expense_account_id: e.target.value })}>
                <option value="">{T("Choose…", "اختر…")}</option>{accts.data?.map((a) => <option key={a.id} value={a.id}>{a.code} · {nm(isRTL, a.name_en, a.name_ar)}</option>)}
              </select>
            </Field>
            <div className="grid grid-cols-2 gap-3">
              <Field id="pc_amt" label={T("Amount before VAT", "المبلغ قبل الضريبة")}><Input id="pc_amt" type="number" step="0.01" min="0" required dir="ltr" value={dlg?.amount ?? ""} onChange={(e) => setDlg((s) => s && { ...s, amount: e.target.value })} /></Field>
              <Field id="pc_vat" label={T("VAT on the receipt", "الضريبة في الإيصال")}><Input id="pc_vat" type="number" step="0.01" min="0" dir="ltr" value={dlg?.vat ?? ""} onChange={(e) => setDlg((s) => s && { ...s, vat: e.target.value })} /></Field>
              <Field id="pc_date" label={T("Date", "التاريخ")}><Input id="pc_date" type="date" max={today()} required value={dlg?.date ?? ""} onChange={(e) => setDlg((s) => s && { ...s, date: e.target.value })} /></Field>
              <Field id="pc_ref" label={T("Receipt number", "رقم الإيصال")}><Input id="pc_ref" dir="ltr" value={dlg?.receipt_ref ?? ""} onChange={(e) => setDlg((s) => s && { ...s, receipt_ref: e.target.value })} /></Field>
            </div>
            <p className="text-sm text-end" dir="ltr">{T("Total", "الإجمالي")}: <b>{num(total)}</b>{chosen ? ` / ${T("free", "المتاح")} ${num(chosen.free)}` : ""}</p>
            <DialogFooter><Button type="submit" disabled={total <= 0 || (!!chosen && total > chosen.free + 0.004)}>{T("Record", "تسجيل")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
