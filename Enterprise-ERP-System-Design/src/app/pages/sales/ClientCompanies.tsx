import { useState } from "react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useApi } from "../../hooks/useApi";
import { ErrorBox, Field } from "../../components/inventory/common";
import { SalesNav } from "../../components/sales/SalesNav";

interface Summary { orders: number; kg_ordered: number; revenue: number; invoiced_with_vat: number; credit_notes: number; collected: number; open: number; overdue: number; cost_of_goods: number; bought_cost: number; bought_kg: number;
  returned_to_sellers_kg: number; prep_input_kg: number; prep_output_kg: number; lost_kg: number; lost_cost: number; bad_debts: number; profit: number; margin_pct: number | null; loss_pct: number | null; high_grade_pct: number | null }
interface Row extends Summary { customer_id: number; name: string }
interface Detail { customer: { id: number; name: string; code: string | null; tax_id: string | null; phone: string | null; credit_limit: string | null; payment_terms: string | null };
  contract: { target_margin_pct: string | null; default_box_kg: string | null; contract_grade: string | null; contract_ref: string | null; contract_notes: string | null } | null; summary: Summary;
  orders: { id: number; number: string; status: string; due_date: string | null; inbound_number: string | null; kg: number; purchase_lists: string | null; lost_kg: number }[];
  invoices: { id: number; number: string; due_date: string; open_amount: number; overdue_days: number }[]; months: { month: string; revenue: number; cogs: number; profit: number }[] }
const n2 = (v: number | null | undefined) => (v === null || v === undefined ? "—" : Number(v).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
const GRADE: Record<string, [string, string]> = { A: ["High", "عالية"], B: ["Second", "درجة ثانية"], C: ["Low", "منخفضة"] };

/** every client company we sell to, and when one is opened: its orders, what it cost us, what was lost, the money, profit and quality */
export function ClientCompanies() {
  const { isRTL } = useI18n();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const [from, setFrom] = useState(`${new Date().getFullYear()}-01-01`);
  const [to, setTo] = useState(new Date().toLocaleDateString("sv"));
  const list = useApi<{ clients: Row[]; totals: Record<string, number> }>(`/client-overview?from=${from}&to=${to}`);
  const [open, setOpen] = useState<number | null>(null);
  const d = useApi<Detail>(open ? `/client-overview/${open}?from=${from}&to=${to}` : null);
  const align = isRTL ? "text-right" : "text-left";
  const max = Math.max(1, ...(d.data?.months ?? []).map((m) => m.revenue));
  const kpi = (s: Summary): [string, string, boolean?][] => [
    [T("Orders", "الطلبيات"), `${s.orders} · ${Math.round(s.kg_ordered).toLocaleString()} kg`], [T("Sales (before VAT)", "المبيعات (قبل الضريبة)"), n2(s.revenue)], [T("Collected", "المحصّل"), n2(s.collected)],
    [T("Still owed", "المتبقي عليه"), n2(s.open), s.overdue > 0], [T("Cost of the goods", "تكلفة البضاعة"), n2(s.cost_of_goods)], [T("Bought for its orders", "مشتريات لطلبياته"), `${n2(s.bought_cost)} · ${Math.round(s.bought_kg)} kg`],
    [T("Lost in preparation", "الهالك في التجهيز"), `${Math.round(s.lost_kg)} kg · ${n2(s.lost_cost)}`, s.lost_kg > 0], [T("Returned to sellers", "مرتجع للبائعين"), `${Math.round(s.returned_to_sellers_kg)} kg`],
    [T("Credit notes / bad debts", "إشعارات دائنة / ديون معدومة"), `${n2(s.credit_notes)} / ${n2(s.bad_debts)}`], [T("Profit", "الربح"), `${n2(s.profit)}${s.margin_pct !== null ? ` (${s.margin_pct}%)` : ""}`, s.profit < 0],
    [T("Loss rate", "نسبة الهالك"), s.loss_pct !== null ? `${s.loss_pct}%` : "—"], [T("High grade share", "نسبة الدرجة العالية"), s.high_grade_pct !== null ? `${s.high_grade_pct}%` : "—"],
  ];

  return (
    <div className="space-y-6">
      <SalesNav />
      <div className="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Client companies", "الشركات العميلة")}</h1>
          <p className="text-muted-foreground mt-1">{T("Every company we sell to: what it ordered, what it cost us, what was lost on the way, what it paid and still owes, and the profit. Open one for all its details.", "كل شركة نبيع لها: ما طلبته، وما كلّفنا، وما هلك في الطريق، وما دفعته وما عليها، والربح. افتح أي شركة لكل تفاصيلها.")}</p>
        </div>
        <div className="flex gap-2"><Field id="cc_f" label={T("From", "من")}><Input id="cc_f" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field><Field id="cc_t" label={T("To", "إلى")}><Input id="cc_t" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field></div>
      </div>
      <ErrorBox message={list.error || d.error} />
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Company", "الشركة")}</TableHead><TableHead className={align}>{T("Orders", "الطلبيات")}</TableHead><TableHead className={align}>{T("Sales", "المبيعات")}</TableHead>
            <TableHead className={align}>{T("Collected", "المحصّل")}</TableHead><TableHead className={align}>{T("Owed", "المتبقي")}</TableHead><TableHead className={align}>{T("Lost", "الهالك")}</TableHead>
            <TableHead className={align}>{T("Profit", "الربح")}</TableHead><TableHead className={align}>{T("Quality", "الجودة")}</TableHead>
          </TableRow></TableHeader>
          <TableBody>
            {list.data?.clients.map((c) => (
              <TableRow key={c.customer_id} className={`cursor-pointer ${open === c.customer_id ? "bg-muted" : ""}`} onClick={() => setOpen(c.customer_id)}>
                <TableCell className="font-medium">{c.name}</TableCell><TableCell>{c.orders}</TableCell><TableCell dir="ltr" className="font-mono">{n2(c.revenue)}</TableCell>
                <TableCell dir="ltr" className="font-mono">{n2(c.collected)}</TableCell><TableCell dir="ltr" className={`font-mono ${c.overdue > 0 ? "text-red-700" : ""}`}>{n2(c.open)}</TableCell>
                <TableCell dir="ltr" className="text-sm">{Math.round(c.lost_kg)} kg</TableCell>
                <TableCell dir="ltr" className={`font-mono ${c.profit < 0 ? "text-red-700" : "text-emerald-700"}`}>{n2(c.profit)}{c.margin_pct !== null ? ` (${c.margin_pct}%)` : ""}</TableCell>
                <TableCell dir="ltr">{c.high_grade_pct !== null ? `${c.high_grade_pct}%` : "—"}</TableCell>
              </TableRow>
            ))}
            {list.data && list.data.clients.length === 0 && <TableRow><TableCell colSpan={8} className="text-center text-muted-foreground">{T("No client companies yet", "لا شركات بعد")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>

      {d.data && (
        <Card className="p-6 space-y-5">
          <div className="flex flex-wrap items-center gap-3">
            <h2 className="text-2xl font-bold">{d.data.customer.name}</h2>
            {d.data.contract?.contract_grade && <Badge className="bg-violet-600 hover:bg-violet-600">{T("buys", "يشتري")} {T(GRADE[d.data.contract.contract_grade][0], GRADE[d.data.contract.contract_grade][1])}</Badge>}
            {d.data.contract?.contract_ref && <Badge variant="outline">{T("contract", "العقد")} {d.data.contract.contract_ref}</Badge>}
            {d.data.contract?.target_margin_pct && <Badge variant="outline">{T("target margin", "الربح المستهدف")} {d.data.contract.target_margin_pct}%</Badge>}
          </div>
          {d.data.contract?.contract_notes && <p className="text-sm text-muted-foreground">{d.data.contract.contract_notes}</p>}
          <div className="grid grid-cols-2 md:grid-cols-4 gap-3">{kpi(d.data.summary).map(([k, v, warn]) => <div key={k} className={`border rounded-lg p-3 ${warn ? "border-red-300 bg-red-50" : ""}`}><p className="text-xs text-muted-foreground">{k}</p><p className="font-bold" dir="ltr">{v}</p></div>)}</div>
          {d.data.months.length > 0 && (
            <div>
              <p className="font-semibold mb-2">{T("Last 12 months: sales and profit", "آخر 12 شهراً: المبيعات والربح")}</p>
              <div className="flex items-end gap-2 h-40" dir="ltr">
                {d.data.months.map((m) => (
                  <div key={m.month} className="flex-1 flex flex-col items-center gap-1" title={`${m.month}: ${n2(m.revenue)} / ${n2(m.profit)}`}>
                    <div className="w-full flex items-end gap-0.5 h-32">
                      <div className="flex-1 bg-sky-500 rounded-t" style={{ height: `${(m.revenue / max) * 100}%` }} />
                      <div className={`flex-1 rounded-t ${m.profit < 0 ? "bg-red-500" : "bg-emerald-500"}`} style={{ height: `${(Math.abs(m.profit) / max) * 100}%` }} />
                    </div>
                    <span className="text-[10px] text-muted-foreground">{m.month.slice(2)}</span>
                  </div>
                ))}
              </div>
              <p className="text-xs text-muted-foreground mt-1">{T("blue = sales, green = profit", "الأزرق = المبيعات، الأخضر = الربح")}</p>
            </div>
          )}
          <div className="overflow-x-auto">
            <p className="font-semibold mb-2">{T("Its orders", "طلبياته")}</p>
            <Table>
              <TableHeader><TableRow><TableHead className={align}>{T("Order", "الطلب")}</TableHead><TableHead className={align}>{T("From e-mail", "من البريد")}</TableHead><TableHead className={align}>kg</TableHead><TableHead className={align}>{T("Purchase lists", "قوائم الشراء")}</TableHead><TableHead className={align}>{T("Lost", "الهالك")}</TableHead><TableHead className={align}>{T("Status", "الحالة")}</TableHead></TableRow></TableHeader>
              <TableBody>{d.data.orders.map((o) => <TableRow key={o.id}><TableCell className="font-mono">{o.number}</TableCell><TableCell className="font-mono text-sm">{o.inbound_number ?? "—"}</TableCell><TableCell dir="ltr">{o.kg}</TableCell><TableCell className="text-sm">{o.purchase_lists ?? "—"}</TableCell><TableCell dir="ltr">{o.lost_kg || "—"}</TableCell><TableCell>{o.status}</TableCell></TableRow>)}</TableBody>
            </Table>
          </div>
          {d.data.invoices.length > 0 && <div className="text-sm"><p className="font-semibold mb-1">{T("Invoices still open", "الفواتير غير المسددة")}</p>{d.data.invoices.map((i) => <p key={i.id}><span className="font-mono">{i.number}</span> · <span dir="ltr">{n2(i.open_amount)}</span>{i.overdue_days > 0 && <span className="text-red-700"> · {i.overdue_days} {T("days late", "يوم تأخير")}</span>}</p>)}</div>}
        </Card>
      )}
    </div>
  );
}
