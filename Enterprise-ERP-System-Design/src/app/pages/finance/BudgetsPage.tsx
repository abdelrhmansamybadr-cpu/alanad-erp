import { useState } from "react";
import { toast } from "sonner";
import { Card } from "../../components/ui/card";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, put } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { FinanceNav, GlAccount, num } from "../../components/finance/common";

interface BudgetAcct { account_id: number; code: string; name_en: string; name_ar: string | null; type: string; months: number[]; total: number }
const MONTHS_EN = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
const MONTHS_AR = ["ينا", "فبر", "مار", "أبر", "ماي", "يون", "يول", "أغس", "سبت", "أكت", "نوف", "ديس"];

export function BudgetsPage() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const [year, setYear] = useState(new Date().getFullYear());
  const b = useApi<{ year: number; accounts: BudgetAcct[] }>(`/budgets?year=${year}`);
  const gl = useApi<GlAccount[]>("/gl-accounts?postable=1");
  const [acct, setAcct] = useState("");
  const [months, setMonths] = useState<string[]>(Array(12).fill(""));
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const M = isRTL ? MONTHS_AR : MONTHS_EN;
  const pl = (gl.data ?? []).filter((a) => a.type === "revenue" || a.type === "expense");
  const pick = (id: string) => {
    setAcct(id);
    const ex = b.data?.accounts.find((a) => String(a.account_id) === id);
    setMonths(ex ? ex.months.map((v) => (v ? String(v) : "")) : Array(12).fill(""));
  };
  const save = async () => {
    setError("");
    try { await put("/budgets", { year, account_id: Number(acct), months: months.map((v) => Number(v) || 0) }); toast.success(T("Budget saved", "تم حفظ الموازنة")); b.reload(); }
    catch (e: any) { setError(e.message); }
  };

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Budgets", "الموازنات")}</h1>
        <p className="text-muted-foreground mt-1">{T("A planned amount for each revenue and expense account per month. The income statement shows it next to what really happened.", "مبلغ مخطط لكل حساب إيرادات ومصروفات لكل شهر، وتعرضه قائمة الدخل بجانب الفعلي.")}</p>
      </div>
      <ErrorBox message={b.error || error} />
      <div className="flex gap-3 items-end">
        <Field id="bd_year" label={T("Year", "السنة")} className="w-32"><Input id="bd_year" type="number" value={year} onChange={(e) => setYear(Number(e.target.value))} /></Field>
      </div>
      {can("budgets", "edit") && (
        <Card className="p-6 space-y-3">
          <Field id="bd_acct" label={T("Account", "الحساب")}>
            <select id="bd_acct" className={selectClass} value={acct} onChange={(e) => pick(e.target.value)}>
              <option value="">{T("Choose an account…", "اختر حساباً…")}</option>{pl.map((a) => <option key={a.id} value={a.id}>{a.code} · {nm(isRTL, a.name_en, a.name_ar)}</option>)}
            </select>
          </Field>
          {acct && (
            <>
              <div className="grid grid-cols-3 sm:grid-cols-6 lg:grid-cols-12 gap-2">
                {months.map((v, i) => (
                  <Field key={i} id={`bd_m${i}`} label={M[i]}><Input id={`bd_m${i}`} type="number" step="0.01" min="0" dir="ltr" value={v} onChange={(e) => setMonths((s) => s.map((x, j) => (j === i ? e.target.value : x)))} /></Field>
                ))}
              </div>
              <div className="flex justify-between items-center">
                <span className="text-sm" dir="ltr">{T("Year total", "إجمالي السنة")}: <b>{num(months.reduce((s, v) => s + (Number(v) || 0), 0))}</b></span>
                <Button onClick={save}>{T("Save", "حفظ")}</Button>
              </div>
            </>
          )}
        </Card>
      )}
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Account", "الحساب")}</TableHead>
            {M.map((m) => <TableHead key={m} className={align}>{m}</TableHead>)}
            <TableHead className={align}>{T("Year", "السنة")}</TableHead>
          </TableRow></TableHeader>
          <TableBody>
            {b.data?.accounts.map((a) => (
              <TableRow key={a.account_id} className="cursor-pointer" onClick={() => pick(String(a.account_id))}>
                <TableCell className="whitespace-nowrap">{a.code} · {nm(isRTL, a.name_en, a.name_ar)}</TableCell>
                {a.months.map((v, i) => <TableCell key={i} dir="ltr" className="font-mono text-xs">{v ? num(v) : ""}</TableCell>)}
                <TableCell dir="ltr" className="font-mono font-semibold">{num(a.total)}</TableCell>
              </TableRow>
            ))}
            {b.data && b.data.accounts.length === 0 && <TableRow><TableCell colSpan={14} className="text-center text-muted-foreground">{T("No budget for this year", "لا موازنة لهذه السنة")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>
    </div>
  );
}
