import { useState } from "react";
import { Card } from "../../components/ui/card";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useApi } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { FinanceNav, GlAccount, num, today } from "../../components/finance/common";

interface Ledger { account: { code: string; name_en: string; name_ar: string | null }; opening_balance: number; closing_balance: number; total_debit: number; total_credit: number;
  rows: { id: number; date: string; number: string; description: string; memo: string | null; party: string | null; cost_center: string | null; debit: number; credit: number; balance: number }[] }
interface CC { id: number; code: string; name: string }
interface CCRow { cost_center_id: number | null; code: string | null; name: string; revenue: number; expenses: number; profit: number }

/** SAP FBL3 / Odoo general ledger: one account, every line, a running balance; plus profit by cost centre */
export function AccountLedger() {
  const { isRTL } = useI18n();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const gl = useApi<GlAccount[]>("/gl-accounts?postable=1");
  const ccs = useApi<CC[]>("/cost-centers");
  const [acct, setAcct] = useState("");
  const [cc, setCc] = useState("");
  const [from, setFrom] = useState(`${new Date().getFullYear()}-01-01`);
  const [to, setTo] = useState(today());
  const led = useApi<Ledger>(acct ? `/finance-reports/account-ledger?account_id=${acct}&from=${from}&to=${to}${cc ? `&cost_center_id=${cc}` : ""}` : null);
  const ccr = useApi<{ cost_centers: CCRow[] }>(`/finance-reports/cost-centers?from=${from}&to=${to}`);
  const align = isRTL ? "text-right" : "text-left";

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Account ledger", "دفتر الأستاذ")}</h1>
          <p className="text-muted-foreground mt-1">{T("Every line posted to one account, with the running balance, the customer / supplier and the cost centre.", "كل قيد على حساب واحد مع الرصيد الجاري والعميل / المورد ومركز التكلفة.")}</p>
        </div>
        <div className="flex flex-wrap gap-2 items-end">
          <Field id="al_acct" label={T("Account", "الحساب")} className="w-64"><select id="al_acct" className={selectClass} value={acct} onChange={(e) => setAcct(e.target.value)}><option value="">{T("Choose…", "اختر…")}</option>{gl.data?.map((a) => <option key={a.id} value={a.id}>{a.code} · {nm(isRTL, a.name_en, a.name_ar)}</option>)}</select></Field>
          <Field id="al_cc" label={T("Cost centre", "مركز التكلفة")} className="w-44"><select id="al_cc" className={selectClass} value={cc} onChange={(e) => setCc(e.target.value)}><option value="">{T("All", "الكل")}</option>{ccs.data?.map((c) => <option key={c.id} value={c.id}>{c.code} · {c.name}</option>)}</select></Field>
          <Field id="al_from" label={T("From", "من")}><Input id="al_from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field>
          <Field id="al_to" label={T("To", "إلى")}><Input id="al_to" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field>
          <Button variant="outline" onClick={() => window.print()}>{T("Print", "طباعة")}</Button>
        </div>
      </div>
      <ErrorBox message={led.error || ccr.error} />
      {led.data && (
        <Card className="p-6 overflow-x-auto">
          <p className="font-semibold mb-2">{led.data.account.code} · {nm(isRTL, led.data.account.name_en, led.data.account.name_ar)}</p>
          <Table>
            <TableHeader><TableRow>
              <TableHead className={align}>{T("Date", "التاريخ")}</TableHead><TableHead className={align}>{T("Entry", "القيد")}</TableHead><TableHead className={align}>{T("Party", "الطرف")}</TableHead>
              <TableHead className={align}>{T("Cost centre", "مركز التكلفة")}</TableHead><TableHead className={align}>{T("Debit", "مدين")}</TableHead><TableHead className={align}>{T("Credit", "دائن")}</TableHead><TableHead className={align}>{T("Balance", "الرصيد")}</TableHead>
            </TableRow></TableHeader>
            <TableBody>
              <TableRow className="bg-muted/40"><TableCell colSpan={6}>{T("Opening balance", "الرصيد الافتتاحي")}</TableCell><TableCell dir="ltr" className="font-mono">{num(led.data.opening_balance)}</TableCell></TableRow>
              {led.data.rows.map((r) => (
                <TableRow key={r.id}>
                  <TableCell dir="ltr" className="text-sm">{r.date}</TableCell>
                  <TableCell className="text-sm"><span className="font-mono">{r.number}</span> · {r.description}{r.memo ? ` · ${r.memo}` : ""}</TableCell>
                  <TableCell className="text-sm">{r.party ?? ""}</TableCell><TableCell className="text-sm">{r.cost_center ?? ""}</TableCell>
                  <TableCell dir="ltr" className="font-mono">{r.debit ? num(r.debit) : ""}</TableCell><TableCell dir="ltr" className="font-mono">{r.credit ? num(r.credit) : ""}</TableCell>
                  <TableCell dir="ltr" className="font-mono">{num(r.balance)}</TableCell>
                </TableRow>
              ))}
              <TableRow className="font-bold bg-muted/40"><TableCell colSpan={4}>{T("Totals and closing balance", "المجاميع والرصيد الختامي")}</TableCell><TableCell dir="ltr" className="font-mono">{num(led.data.total_debit)}</TableCell><TableCell dir="ltr" className="font-mono">{num(led.data.total_credit)}</TableCell><TableCell dir="ltr" className="font-mono">{num(led.data.closing_balance)}</TableCell></TableRow>
            </TableBody>
          </Table>
        </Card>
      )}
      <Card className="p-6 overflow-x-auto">
        <p className="font-semibold mb-2">{T("Profit by cost centre", "الربح حسب مركز التكلفة")}</p>
        <Table>
          <TableHeader><TableRow><TableHead className={align}>{T("Cost centre", "مركز التكلفة")}</TableHead><TableHead className={align}>{T("Revenue", "الإيرادات")}</TableHead><TableHead className={align}>{T("Expenses", "المصروفات")}</TableHead><TableHead className={align}>{T("Profit", "الربح")}</TableHead></TableRow></TableHeader>
          <TableBody>
            {ccr.data?.cost_centers.map((c) => (
              <TableRow key={c.cost_center_id ?? 0}><TableCell>{c.cost_center_id ? `${c.code} · ${c.name}` : T("Not assigned", "غير محدد")}</TableCell>
                <TableCell dir="ltr" className="font-mono">{num(c.revenue)}</TableCell><TableCell dir="ltr" className="font-mono">{num(c.expenses)}</TableCell><TableCell dir="ltr" className={`font-mono ${c.profit < 0 ? "text-red-700" : ""}`}>{num(c.profit)}</TableCell></TableRow>
            ))}
          </TableBody>
        </Table>
      </Card>
    </div>
  );
}
