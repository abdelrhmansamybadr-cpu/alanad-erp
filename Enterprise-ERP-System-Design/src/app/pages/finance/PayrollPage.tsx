import { useState } from "react";
import { toast } from "sonner";
import { Plus } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post, put } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass } from "../../components/inventory/common";
import { StatusBadge } from "../../components/procurement/common";
import { FinanceNav, TreasuryAccount, num, today, downloadAuthed } from "../../components/finance/common";

interface Run { id: number; number: string; period: string; status: string; gross: number; deductions: number; gosi_employee: number; gosi_employer: number; net: number; created_by: number; paid_at: string | null; gosi_entry_id: number | null }
interface Line { id: number; employee_id: number; employee_name: string; saudi: boolean; basic: number; allowances: number; overtime: number; deductions: number; gosi_employee: number; gosi_employer: number; net: number; iban: string | null }
interface RunDetail extends Run { lines: Line[] }

export function PayrollPage() {
  const { isRTL } = useI18n();
  const { me, can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const runs = useApi<Run[]>("/payroll-runs");
  const banks = useApi<TreasuryAccount[]>(can("treasury", "view") || can("treasury", "lookup") || can("payroll-runs", "approve") ? "/treasury/accounts" : null);
  const [open, setOpen] = useState<number | null>(null);
  const run = useApi<RunDetail>(open ? `/payroll-runs/${open}` : null);
  const [period, setPeriod] = useState(new Date().toLocaleDateString("sv").slice(0, 7));
  const [bank, setBank] = useState("");
  const [payDate, setPayDate] = useState(today());
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const d = run.data;
  const go = async (fn: () => Promise<any>, ok: string) => {
    setError("");
    try { const r = await fn(); toast.success(ok); if (r?.id) setOpen(r.id); runs.reload(); run.reload(); } catch (e: any) { setError(e.message); }
  };
  const edit = (l: Line, f: "allowances" | "overtime" | "deductions", v: string) => go(() => put(`/payroll-runs/${d!.id}/lines/${l.id}`, { [f]: Number(v) || 0 }), T("Saved", "تم الحفظ"));
  const bankList = (banks.data ?? []).filter((a) => a.kind === "bank" && a.is_active);

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Payroll", "الرواتب")}</h1>
          <p className="text-muted-foreground mt-1">{T("One run per month from the employees' salaries, with GOSI (Saudi 9.75% / 11.75%, non-Saudi 2% on the company). Another person approves; then it is paid and the bank file downloaded.", "مسير شهري من رواتب الموظفين مع التأمينات (السعودي 9.75% / 11.75%، وغير السعودي 2% على المنشأة). يعتمده شخص آخر ثم يُصرف ويُنزَّل ملف البنك.")}</p>
        </div>
        {can("payroll-runs", "create") && (
          <div className="flex gap-2 items-end">
            <Field id="pr_period" label={T("Month", "الشهر")}><Input id="pr_period" type="month" value={period} onChange={(e) => setPeriod(e.target.value)} /></Field>
            <Button className="gap-2" onClick={() => go(() => post("/payroll-runs", { period }), T("Payroll prepared", "تم إعداد المسير"))}><Plus className="h-4 w-4" />{T("Prepare", "إعداد")}</Button>
          </div>
        )}
      </div>
      <ErrorBox message={runs.error || error} />
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Run", "المسير")}</TableHead><TableHead className={align}>{T("Month", "الشهر")}</TableHead>
            <TableHead className={align}>{T("Gross", "الإجمالي")}</TableHead><TableHead className={align}>GOSI</TableHead><TableHead className={align}>{T("Net", "الصافي")}</TableHead><TableHead className={align}>{T("Status", "الحالة")}</TableHead>
          </TableRow></TableHeader>
          <TableBody>
            {runs.data?.map((r) => (
              <TableRow key={r.id} className={`cursor-pointer ${open === r.id ? "bg-muted" : ""}`} onClick={() => setOpen(r.id)}>
                <TableCell className="font-mono">{r.number}</TableCell><TableCell dir="ltr">{r.period}</TableCell>
                <TableCell dir="ltr" className="font-mono">{num(r.gross)}</TableCell><TableCell dir="ltr" className="font-mono">{num(r.gosi_employee + r.gosi_employer)}</TableCell>
                <TableCell dir="ltr" className="font-mono">{num(r.net)}</TableCell>
                <TableCell>{r.status === "Paid" ? <Badge className="bg-teal-700 hover:bg-teal-700">{T("Paid", "مصروف")}</Badge> : r.status === "Draft" ? <Badge variant="outline">{T("Draft", "مسودة")}</Badge> : <StatusBadge status={r.status} isRTL={isRTL} />}</TableCell>
              </TableRow>
            ))}
            {runs.data && runs.data.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{T("No payroll yet", "لا توجد مسيرات بعد")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>

      {d && (
        <Card className="p-6 space-y-4 overflow-x-auto">
          <div className="flex flex-wrap gap-2 items-end">
            <h2 className="text-xl font-semibold me-auto">{d.number} · <span dir="ltr">{d.period}</span></h2>
            {d.status === "Draft" && can("payroll-runs", "approve") && d.created_by !== me?.id && <Button onClick={() => go(() => post(`/payroll-runs/${d.id}/approve`, {}), T("Approved and posted", "تم الاعتماد والترحيل"))}>{T("Approve", "اعتماد")}</Button>}
            {d.status === "Draft" && d.created_by === me?.id && <span className="text-sm text-muted-foreground">{T("Another person approves it", "يعتمده شخص آخر")}</span>}
            {d.status === "Draft" && <Button variant="ghost" className="text-red-700" onClick={() => go(() => post(`/payroll-runs/${d.id}/cancel`, {}), T("Cancelled", "أُلغي"))}>{T("Cancel", "إلغاء")}</Button>}
            {(d.status === "Approved" || (d.status === "Paid" && !d.gosi_entry_id)) && can("payroll-runs", "approve") && (
              <>
                <select aria-label="bank" className={`${selectClass} w-48`} value={bank} onChange={(e) => setBank(e.target.value)}>
                  <option value="">{T("From bank…", "من البنك…")}</option>{bankList.map((a) => <option key={a.id} value={a.id}>{a.name} ({num(a.balance)})</option>)}
                </select>
                <Input aria-label="date" type="date" className="w-40" value={payDate} onChange={(e) => setPayDate(e.target.value)} />
                {d.status === "Approved" && <Button disabled={!bank} onClick={() => go(() => post(`/payroll-runs/${d.id}/pay`, { account_id: Number(bank), date: payDate }), T("Salaries paid", "تم صرف الرواتب"))}>{T("Pay salaries", "صرف الرواتب")}</Button>}
                {!d.gosi_entry_id && <Button variant="outline" disabled={!bank} onClick={() => go(() => post(`/payroll-runs/${d.id}/pay-gosi`, { account_id: Number(bank), date: payDate }), T("GOSI paid", "تم سداد التأمينات"))}>{T("Pay GOSI", "سداد التأمينات")}</Button>}
              </>
            )}
            <Button variant="outline" onClick={() => downloadAuthed(`/payroll-runs/${d.id}/bank-file`, `payroll-${d.period}.csv`)}>{T("Bank file", "ملف البنك")}</Button>
          </div>
          <Table>
            <TableHeader><TableRow>
              <TableHead className={align}>{T("Employee", "الموظف")}</TableHead><TableHead className={align}>{T("Basic", "الأساسي")}</TableHead>
              <TableHead className={align}>{T("Allowances", "البدلات")}</TableHead><TableHead className={align}>{T("Overtime", "إضافي")}</TableHead><TableHead className={align}>{T("Deductions", "خصومات")}</TableHead>
              <TableHead className={align}>{T("GOSI (employee / company)", "التأمينات (موظف / منشأة)")}</TableHead><TableHead className={align}>{T("Net", "الصافي")}</TableHead>
            </TableRow></TableHeader>
            <TableBody>
              {d.lines.map((l) => (
                <TableRow key={l.id}>
                  <TableCell>{l.employee_name} {l.saudi && <Badge variant="outline" className="ms-1">{T("Saudi", "سعودي")}</Badge>}{!l.iban && <span className="text-xs text-amber-700 ms-1">{T("no IBAN", "بدون آيبان")}</span>}</TableCell>
                  <TableCell dir="ltr" className="font-mono">{num(l.basic)}</TableCell>
                  {(["allowances", "overtime", "deductions"] as const).map((f) => (
                    <TableCell key={f}>{d.status === "Draft" ? <Input aria-label={`${f} ${l.employee_name}`} className="w-24" type="number" step="0.01" min="0" dir="ltr" defaultValue={l[f] || ""} onBlur={(e) => Number(e.target.value || 0) !== l[f] && edit(l, f, e.target.value)} /> : <span dir="ltr" className="font-mono">{num(l[f])}</span>}</TableCell>
                  ))}
                  <TableCell dir="ltr" className="font-mono text-sm">{num(l.gosi_employee)} / {num(l.gosi_employer)}</TableCell>
                  <TableCell dir="ltr" className="font-mono font-semibold">{num(l.net)}</TableCell>
                </TableRow>
              ))}
              <TableRow className="font-bold bg-muted/40"><TableCell>{T("Total", "الإجمالي")}</TableCell><TableCell colSpan={4} dir="ltr" className="font-mono">{num(d.gross)}</TableCell><TableCell dir="ltr" className="font-mono">{num(d.gosi_employee)} / {num(d.gosi_employer)}</TableCell><TableCell dir="ltr" className="font-mono">{num(d.net)}</TableCell></TableRow>
            </TableBody>
          </Table>
        </Card>
      )}
    </div>
  );
}
