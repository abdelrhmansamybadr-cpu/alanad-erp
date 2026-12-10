import { useState } from "react";
import { toast } from "sonner";
import { CheckCircle2, AlertTriangle, XCircle } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass } from "../../components/inventory/common";
import { StatusBadge } from "../../components/procurement/common";
import { FinanceNav, TreasuryAccount, num } from "../../components/finance/common";

interface Check { key: string; ok: boolean; blocking: boolean; count: number; message: string }
interface Status { closed_until: string | null; log: { id: number; action: string; closed_until: string | null; previous: string | null; note: string | null; created_at: string; user_name: string | null }[] }
interface Vat { id: number; number: string; period_from: string; period_to: string; output_vat: number; input_vat: number; net: number; status: string; paid_on: string | null }
interface VatPreview { sales: number; sales_credit_notes: number; purchases: number; output_vat: number; input_vat: number; net: number }
const ymd = (d: Date) => d.toLocaleDateString("sv");
const lastMonth = () => { const d = new Date(); return [ymd(new Date(d.getFullYear(), d.getMonth() - 1, 1)), ymd(new Date(d.getFullYear(), d.getMonth(), 0))]; };

export function ClosingPage() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const fin = can("finance-close", "approve");
  const st = useApi<Status>("/finance-close");
  const [to, setTo] = useState(lastMonth()[1]);
  const checks = useApi<Check[]>(`/finance-close/checks?to=${to}`);
  const [note, setNote] = useState("");
  const [reason, setReason] = useState("");
  const [year, setYear] = useState(new Date().getFullYear() - 1);
  const [[vf, vt], setVp] = useState(lastMonth());
  const preview = useApi<VatPreview>(`/finance-close/vat-preview?from=${vf}&to=${vt}`);
  const vats = useApi<Vat[]>("/finance-close/vat-returns");
  const banks = useApi<TreasuryAccount[]>("/treasury/accounts");
  const [bank, setBank] = useState("");
  const [zYear, setZYear] = useState(new Date().getFullYear() - 1);
  const [zAmt, setZAmt] = useState("");
  const zp = useApi<{ base: number; equity: number; provisions: number; fixed_assets_net: number; rate_pct: number; amount: number; note: string }>(fin ? `/finance-close/zakat?year=${zYear}` : null);
  const zlist = useApi<{ id: number; year: number; amount: string; status: string; paid_on: string | null }[]>(fin ? "/finance-close/zakat" : null);
  const eo = useApi<{ required: number; booked: number; adjustment: number; employees: { employee_id: number; name: string; years: number; amount: number }[]; employees_without_joining_date: number }>(fin ? `/finance-close/eosb?as_of=${to}` : null);
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const open = (checks.data ?? []).filter((c) => !c.ok);
  const blocked = open.some((c) => c.blocking);
  const go = async (fn: () => Promise<any>, ok: string) => {
    setError("");
    try { await fn(); toast.success(ok); st.reload(); checks.reload(); vats.reload(); preview.reload(); } catch (e: any) { setError(e.message); }
  };
  const ACTION: Record<string, [string, string]> = { close: ["Closed", "إقفال"], reopen: ["Reopened", "إعادة فتح"], year_close: ["Year closed", "إقفال سنة"] };

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Closing and VAT", "الإقفال والضريبة")}</h1>
        <p className="text-muted-foreground mt-1">{st.data?.closed_until ? T(`The books are closed up to ${st.data.closed_until}: nothing can be posted on or before that day.`, `الدفاتر مقفلة حتى ${st.data.closed_until}: لا يُرحَّل شيء بتاريخ قبله.`) : T("No period is closed yet.", "لم تُقفل أي فترة بعد.")}</p>
      </div>
      <ErrorBox message={st.error || error} />

      <Card className="p-6 space-y-4">
        <h2 className="text-lg font-semibold">{T("Close a period", "إقفال فترة")}</h2>
        <Field id="cl_to" label={T("Close up to and including", "إقفال حتى (شاملاً)")} className="max-w-[220px]"><Input id="cl_to" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field>
        <div className="space-y-1">
          {checks.data?.map((c) => (
            <p key={c.key} className="flex items-center gap-2 text-sm">
              {c.ok ? <CheckCircle2 className="h-4 w-4 text-emerald-600" /> : c.blocking ? <XCircle className="h-4 w-4 text-red-600" /> : <AlertTriangle className="h-4 w-4 text-amber-500" />}
              {c.message}
            </p>
          ))}
        </div>
        {fin && (
          <div className="flex flex-wrap gap-2 items-end">
            {open.length > 0 && !blocked && <Field id="cl_note" label={T("Why close with these open points", "سبب الإقفال مع هذه الملاحظات")} className="flex-1 min-w-[260px]"><Input id="cl_note" value={note} onChange={(e) => setNote(e.target.value)} /></Field>}
            <Button disabled={blocked || (open.length > 0 && !note.trim())} onClick={() => go(() => post("/finance-close/close", { to, confirm: open.length > 0, note: note || undefined }), T("Period closed", "تم إقفال الفترة"))}>{T("Close the period", "إقفال الفترة")}</Button>
          </div>
        )}
        {can("finance-close", "reopen") && st.data?.closed_until && (
          <div className="flex flex-wrap gap-2 items-end border-t pt-4">
            <Field id="cl_reason" label={T("Reopen: why", "إعادة الفتح: السبب")} className="flex-1 min-w-[260px]"><Input id="cl_reason" value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
            <Button variant="outline" disabled={!reason.trim()} onClick={() => go(() => post("/finance-close/reopen", { reason }), T("Reopened", "أعيد الفتح"))}>{T("Reopen", "إعادة فتح")}</Button>
          </div>
        )}
      </Card>

      <Card className="p-6 space-y-4">
        <h2 className="text-lg font-semibold">{T("VAT return", "إقرار ضريبة القيمة المضافة")}</h2>
        <div className="flex flex-wrap gap-2 items-end">
          <Field id="vt_from" label={T("From", "من")}><Input id="vt_from" type="date" value={vf} onChange={(e) => setVp([e.target.value, vt])} /></Field>
          <Field id="vt_to" label={T("To", "إلى")}><Input id="vt_to" type="date" value={vt} onChange={(e) => setVp([vf, e.target.value])} /></Field>
        </div>
        {preview.data && (
          <div className="max-w-xl text-sm space-y-1">
            {[[T("Sales (before VAT)", "المبيعات (قبل الضريبة)"), preview.data.sales], [T("Less credit notes", "ناقص الإشعارات الدائنة"), -preview.data.sales_credit_notes], [T("Purchases and expenses with VAT", "المشتريات والمصروفات الخاضعة"), preview.data.purchases],
              [T("Output VAT", "ضريبة المخرجات"), preview.data.output_vat], [T("Input VAT", "ضريبة المدخلات"), preview.data.input_vat]].map(([k, v]) => <div key={String(k)} className="flex justify-between"><span>{k}</span><span dir="ltr" className="font-mono">{num(Number(v))}</span></div>)}
            <div className="flex justify-between font-bold border-t pt-1"><span>{preview.data.net >= 0 ? T("Payable to ZATCA", "مستحق للهيئة") : T("Refundable by ZATCA", "مسترد من الهيئة")}</span><span dir="ltr" className="font-mono">{num(Math.abs(preview.data.net))}</span></div>
          </div>
        )}
        {fin && <Button onClick={() => go(() => post("/finance-close/vat-returns", { from: vf, to: vt }), T("VAT return filed", "تم تسجيل الإقرار"))}>{T("File this return", "تسجيل الإقرار")}</Button>}
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Return", "الإقرار")}</TableHead><TableHead className={align}>{T("Period", "الفترة")}</TableHead>
            <TableHead className={align}>{T("Net", "الصافي")}</TableHead><TableHead className={align}>{T("Status", "الحالة")}</TableHead><TableHead />
          </TableRow></TableHeader>
          <TableBody>
            {vats.data?.map((v) => (
              <TableRow key={v.id}>
                <TableCell className="font-mono">{v.number}</TableCell><TableCell dir="ltr" className="text-sm">{v.period_from} → {v.period_to}</TableCell>
                <TableCell dir="ltr" className="font-mono">{num(v.net)}</TableCell>
                <TableCell>{v.status === "Paid" ? <StatusBadge status="Posted" isRTL={isRTL} /> : <StatusBadge status="Pending" isRTL={isRTL} />}{v.paid_on ? <span className="text-xs ms-2" dir="ltr">{v.paid_on}</span> : null}</TableCell>
                <TableCell className="whitespace-nowrap">
                  {v.status === "Filed" && fin && (
                    <span className="flex gap-2">
                      <select aria-label="bank" className={`${selectClass} w-44`} value={bank} onChange={(e) => setBank(e.target.value)}>
                        <option value="">{T("Bank…", "البنك…")}</option>{(banks.data ?? []).filter((a) => a.kind === "bank").map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                      </select>
                      <Button size="sm" disabled={!bank} onClick={() => go(() => post(`/finance-close/vat-returns/${v.id}/pay`, { account_id: Number(bank) }), v.net >= 0 ? T("Paid", "تم السداد") : T("Refund received", "تم استلام المسترد"))}>{v.net >= 0 ? T("Pay", "سداد") : T("Refund received", "استلام المسترد")}</Button>
                    </span>
                  )}
                </TableCell>
              </TableRow>
            ))}
            {vats.data && vats.data.length === 0 && <TableRow><TableCell colSpan={5} className="text-center text-muted-foreground">{T("No VAT return filed yet", "لم يُسجَّل أي إقرار بعد")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>

      {fin && (
        <Card className="p-6 space-y-3">
          <h2 className="text-lg font-semibold">{T("Zakat", "الزكاة")}</h2>
          <div className="flex flex-wrap gap-2 items-end">
            <Field id="zk_year" label={T("Year", "السنة")} className="w-28"><Input id="zk_year" type="number" value={zYear} onChange={(e) => setZYear(Number(e.target.value))} /></Field>
            <Field id="zk_amt" label={T("Amount from the zakat advisor (optional)", "المبلغ من مستشار الزكاة (اختياري)")} className="w-64"><Input id="zk_amt" type="number" step="0.01" dir="ltr" value={zAmt} onChange={(e) => setZAmt(e.target.value)} /></Field>
            <Button onClick={() => go(() => post("/finance-close/zakat", { year: zYear, amount: zAmt ? Number(zAmt) : undefined }).then((r) => { zlist.reload(); return r; }), T("Zakat booked", "تم قيد الزكاة"))}>{T("Book zakat", "قيد الزكاة")}</Button>
          </div>
          {zp.data && <p className="text-sm">{T("Estimate", "تقدير")}: {T("equity", "حقوق الملكية")} <span dir="ltr">{num(zp.data.equity)}</span> + {T("provisions", "المخصصات")} <span dir="ltr">{num(zp.data.provisions)}</span> − {T("fixed assets", "الأصول الثابتة")} <span dir="ltr">{num(zp.data.fixed_assets_net)}</span> = <b dir="ltr">{num(zp.data.base)}</b> × {zp.data.rate_pct}% = <b dir="ltr">{num(zp.data.amount)}</b>. <span className="text-muted-foreground">{T("Confirm with your zakat advisor.", "يُؤكَّد مع مستشار الزكاة.")}</span></p>}
          {zlist.data?.map((z) => (
            <p key={z.id} className="text-sm flex items-center gap-2"><span dir="ltr">{z.year} · {num(Number(z.amount))}</span> <StatusBadge status={z.status === "Paid" ? "Posted" : "Pending"} isRTL={isRTL} />
              {z.status === "Booked" && <Button size="sm" variant="outline" disabled={!bank} onClick={() => go(() => post(`/finance-close/zakat/${z.id}/pay`, { account_id: Number(bank) }).then((r) => { zlist.reload(); return r; }), T("Zakat paid", "تم سداد الزكاة"))}>{T("Pay from the bank chosen above", "سداد من البنك المختار أعلاه")}</Button>}</p>
          ))}
        </Card>
      )}

      {fin && eo.data && (
        <Card className="p-6 space-y-3">
          <h2 className="text-lg font-semibold">{T("End-of-service provision", "مخصص مكافأة نهاية الخدمة")}</h2>
          <p className="text-sm">{T("Required on", "المطلوب في")} <span dir="ltr">{to}</span>: <b dir="ltr">{num(eo.data.required)}</b> · {T("in the books", "في الدفاتر")} <span dir="ltr">{num(eo.data.booked)}</span> · {T("adjustment", "التسوية")} <b dir="ltr">{num(eo.data.adjustment)}</b>
            {eo.data.employees_without_joining_date > 0 && <span className="text-amber-700"> · {eo.data.employees_without_joining_date} {T("employees have no joining date and are left out", "موظفين بلا تاريخ تعيين ولم يُحتسبوا")}</span>}</p>
          <Button disabled={Math.abs(eo.data.adjustment) < 0.01} onClick={() => go(() => post("/finance-close/eosb", { as_of: to }).then((r) => { eo.reload(); return r; }), T("Provision updated", "تم تحديث المخصص"))}>{T("Book the adjustment", "قيد التسوية")}</Button>
        </Card>
      )}

      {fin && (
        <Card className="p-6 space-y-3">
          <h2 className="text-lg font-semibold">{T("Year-end close", "إقفال السنة المالية")}</h2>
          <p className="text-sm text-muted-foreground">{T("Empties every revenue and expense account of the year into retained earnings on 31 December. Close the periods up to 31 December first. This cannot be undone.", "يُرحّل أرصدة الإيرادات والمصروفات للسنة إلى الأرباح المبقاة في 31 ديسمبر. أقفل الفترات حتى 31 ديسمبر أولاً. لا يمكن التراجع عنه.")}</p>
          <div className="flex gap-2 items-end">
            <Field id="ye_year" label={T("Year", "السنة")} className="w-32"><Input id="ye_year" type="number" value={year} onChange={(e) => setYear(Number(e.target.value))} /></Field>
            <Button variant="destructive" onClick={() => go(() => post("/finance-close/year-end", { year }), T("Year closed into retained earnings", "تم إقفال السنة في الأرباح المبقاة"))}>{T("Close the year", "إقفال السنة")}</Button>
          </div>
        </Card>
      )}

      <Card className="p-6">
        <h2 className="text-lg font-semibold mb-2">{T("History", "السجل")}</h2>
        {st.data?.log.map((l) => (
          <p key={l.id} className="text-sm py-1 border-b last:border-0">
            <b>{isRTL ? ACTION[l.action]?.[1] : ACTION[l.action]?.[0]}</b> <span dir="ltr">{l.closed_until ?? "—"}</span> · {l.user_name} · <span dir="ltr" className="text-muted-foreground">{l.created_at}</span>{l.note ? ` · ${l.note}` : ""}
          </p>
        ))}
        {st.data && st.data.log.length === 0 && <p className="text-sm text-muted-foreground">{T("Nothing yet", "لا شيء بعد")}</p>}
      </Card>
    </div>
  );
}
