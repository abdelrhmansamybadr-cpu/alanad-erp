import { useState } from "react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Tabs, TabsList, TabsTrigger, TabsContent } from "../../components/ui/tabs";
import { useI18n } from "../../context/I18nContext";
import { useApi } from "../../hooks/useApi";
import { ErrorBox, Field, nm } from "../../components/inventory/common";
import { FinanceNav, num, today } from "../../components/finance/common";

interface Row { account_id: number; code: string; name_en: string; name_ar: string | null; amount: number; budget?: number | null }
interface IS { sections: { revenue: Row[]; cost_of_sales: Row[]; expenses: Row[] }; revenue: number; cost_of_sales: number; gross_profit: number; expenses: number; net_profit: number }
interface BS { assets: Row[]; liabilities: Row[]; equity: Row[]; current_profit: number; total_assets: number; total_liabilities: number; total_equity: number; balanced: boolean }
interface CF { opening: number; closing: number; net: number; groups: { section: string; name: string; amount: number }[] }
interface IV { items: { item_id: number; item_name: string; kg: number; value: number; uncosted_kg: number }[]; stock_value: number; ledger_value: number; difference: number }
const CF_AR: Record<string, string> = { "Collections from customers": "التحصيل من العملاء", "Payments to suppliers": "السداد للموردين", "Expenses paid": "مصروفات مدفوعة", "Salaries paid": "رواتب مدفوعة", "VAT paid to ZATCA": "ضريبة مسددة للهيئة",
  "Market buying (cash advances)": "مشتريات السوق (عهد)", "Scrap sales": "بيع الهالك", "Bank charges and interest": "عمولات وفوائد بنكية", "Fixed assets bought": "شراء أصول", "Fixed assets sold": "بيع أصول",
  "Opening balances and capital": "أرصدة افتتاحية ورأس مال", "Other (manual entries)": "أخرى (قيود يدوية)", Other: "أخرى" };

export function Statements() {
  const { isRTL } = useI18n();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const [from, setFrom] = useState(`${new Date().getFullYear()}-01-01`);
  const [to, setTo] = useState(today());
  const is = useApi<IS>(`/finance-reports/income-statement?from=${from}&to=${to}`);
  const bs = useApi<BS>(`/finance-reports/balance-sheet?as_of=${to}`);
  const cf = useApi<CF>(`/finance-reports/cash-flow?from=${from}&to=${to}`);
  const iv = useApi<IV>("/finance-reports/inventory-valuation");
  const line = (label: string, v: number, strong = false, budget?: number | null) => (
    <div className={`flex justify-between py-1 ${strong ? "font-bold border-t mt-1 pt-2" : "text-sm"}`}>
      <span>{label}</span>
      <span className="flex gap-6" dir="ltr">{budget !== undefined && <span className="text-muted-foreground w-28 text-end">{budget !== null ? num(budget) : ""}</span>}<span className="font-mono w-32 text-end">{num(v)}</span></span>
    </div>
  );
  const rows = (rs: Row[], withBudget = false) => rs.map((r) => <div key={r.account_id}>{line(`${r.code} · ${nm(isRTL, r.name_en, r.name_ar)}`, r.amount, false, withBudget ? r.budget ?? null : undefined)}</div>);

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Financial statements", "القوائم المالية")}</h1>
          <p className="text-muted-foreground mt-1">{T("Straight from the ledger: every approved document has already posted its entry.", "مباشرة من الدفاتر: كل مستند معتمد رُحّل قيده تلقائياً.")}</p>
        </div>
        <div className="flex gap-2 items-end">
          <Field id="st_from" label={T("From", "من")}><Input id="st_from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field>
          <Field id="st_to" label={T("To / as of", "إلى / في")}><Input id="st_to" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field>
          <Button variant="outline" onClick={() => window.print()}>{T("Print", "طباعة")}</Button>
        </div>
      </div>
      <ErrorBox message={is.error || bs.error || cf.error} />
      <Tabs defaultValue="is">
        <TabsList className="flex-wrap h-auto">
          <TabsTrigger value="is">{T("Income statement", "قائمة الدخل")}</TabsTrigger>
          <TabsTrigger value="bs">{T("Balance sheet", "المركز المالي")}</TabsTrigger>
          <TabsTrigger value="cf">{T("Cash flow", "التدفقات النقدية")}</TabsTrigger>
          <TabsTrigger value="iv">{T("Stock valuation", "تقييم المخزون")}</TabsTrigger>
        </TabsList>

        <TabsContent value="is">
          {is.data && (
            <Card className="p-6 max-w-3xl">
              <div className="flex justify-end gap-6 text-xs text-muted-foreground" dir="ltr"><span className="w-28 text-end">{T("Budget", "الموازنة")}</span><span className="w-32 text-end">{T("Actual", "الفعلي")}</span></div>
              <p className="font-semibold mt-2">{T("Revenue", "الإيرادات")}</p>{rows(is.data.sections.revenue, true)}
              {line(T("Total revenue", "إجمالي الإيرادات"), is.data.revenue, true)}
              <p className="font-semibold mt-4">{T("Cost of sales", "تكلفة المبيعات")}</p>{rows(is.data.sections.cost_of_sales, true)}
              {line(T("Gross profit", "مجمل الربح"), is.data.gross_profit, true)}
              <p className="font-semibold mt-4">{T("Expenses", "المصروفات")}</p>{rows(is.data.sections.expenses, true)}
              {line(T("Total expenses", "إجمالي المصروفات"), is.data.expenses, true)}
              <div className={`mt-4 p-3 rounded-lg ${is.data.net_profit >= 0 ? "bg-emerald-50" : "bg-red-50"}`}>{line(is.data.net_profit >= 0 ? T("Net profit", "صافي الربح") : T("Net loss", "صافي الخسارة"), is.data.net_profit, true)}</div>
            </Card>
          )}
        </TabsContent>

        <TabsContent value="bs">
          {bs.data && (
            <Card className="p-6 max-w-3xl">
              <p className="text-sm mb-2">{T("As of", "في")} <span dir="ltr">{to}</span> {bs.data.balanced ? <Badge className="ms-2 bg-emerald-600 hover:bg-emerald-600">{T("balanced", "متوازنة")}</Badge> : <Badge variant="destructive" className="ms-2">{T("NOT balanced", "غير متوازنة")}</Badge>}</p>
              <p className="font-semibold">{T("Assets", "الأصول")}</p>{rows(bs.data.assets)}{line(T("Total assets", "إجمالي الأصول"), bs.data.total_assets, true)}
              <p className="font-semibold mt-4">{T("Liabilities", "الالتزامات")}</p>{rows(bs.data.liabilities)}{line(T("Total liabilities", "إجمالي الالتزامات"), bs.data.total_liabilities, true)}
              <p className="font-semibold mt-4">{T("Equity", "حقوق الملكية")}</p>{rows(bs.data.equity)}
              {line(T("Profit of the current year (not yet closed)", "أرباح السنة الحالية (لم تُقفل بعد)"), bs.data.current_profit)}
              {line(T("Total equity", "إجمالي حقوق الملكية"), bs.data.total_equity, true)}
              {line(T("Liabilities + equity", "الالتزامات + حقوق الملكية"), bs.data.total_liabilities + bs.data.total_equity, true)}
            </Card>
          )}
        </TabsContent>

        <TabsContent value="cf">
          {cf.data && (
            <Card className="p-6 max-w-3xl">
              {line(T("Cash and bank at the start", "النقدية والبنوك أول الفترة"), cf.data.opening, true)}
              {(["operating", "investing", "financing"] as const).map((sec) => {
                const g = cf.data!.groups.filter((x) => x.section === sec);
                if (!g.length) return null;
                const label = { operating: T("Operating", "التشغيلية"), investing: T("Investing", "الاستثمارية"), financing: T("Financing and other", "التمويلية وأخرى") }[sec];
                return <div key={sec} className="mt-3"><p className="font-semibold">{label}</p>{g.map((x) => <div key={x.name}>{line(isRTL ? CF_AR[x.name] ?? x.name : x.name, x.amount)}</div>)}</div>;
              })}
              {line(T("Net change", "صافي التغير"), cf.data.net, true)}
              {line(T("Cash and bank at the end", "النقدية والبنوك آخر الفترة"), cf.data.closing, true)}
              <p className="text-xs text-muted-foreground mt-2">{T("Transfers between your own accounts are left out.", "التحويلات بين حساباتك لا تظهر.")}</p>
            </Card>
          )}
        </TabsContent>

        <TabsContent value="iv">
          {iv.data && (
            <Card className="p-6 max-w-3xl">
              {iv.data.items.map((i) => <div key={i.item_id}>{line(`${i.item_name} · ${i.kg} kg${i.uncosted_kg ? ` (${i.uncosted_kg} kg ${T("without cost", "بلا تكلفة")})` : ""}`, i.value)}</div>)}
              {line(T("Stock at cost", "المخزون بالتكلفة"), iv.data.stock_value, true)}
              {line(T("Inventory in the ledger", "المخزون في الدفاتر"), iv.data.ledger_value)}
              <div className={Math.abs(iv.data.difference) < 0.01 ? "text-emerald-700" : "text-amber-700"}>{line(T("Difference (review before closing)", "الفرق (راجعه قبل الإقفال)"), iv.data.difference, true)}</div>
            </Card>
          )}
        </TabsContent>
      </Tabs>
    </div>
  );
}
