import { NavLink, useLocation, useNavigate } from "react-router";
import { ChevronDown } from "lucide-react";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "./dropdown-menu";
import { useI18n } from "../../context/I18nContext";
import { useAccess } from "../../access";

/** [path, English, Arabic, exact match, main tab] — a main tab is always in the bar; the others go under "More" */
export type ModuleTab = [string, string, string, boolean, boolean?];

/**
 * The tab bar of a work module. Only the tabs this person may open. With 5 or fewer they are all shown;
 * with more, the main ones (plus the page you are on) stay in the bar and the rest go under "More", so nobody
 * meets a bar of 12 tabs that needs scrolling.
 */
export function ModuleTabs({ tabs, label }: { tabs: ModuleTab[]; label: string }) {
  const { isRTL } = useI18n();
  const { canOpen } = useAccess();
  const { pathname } = useLocation();
  const navigate = useNavigate();
  const mine = tabs.filter(([to]) => canOpen(to));
  const isHere = ([to, , , end]: ModuleTab) => (end ? pathname === to : pathname === to || pathname.startsWith(to + "/"));
  const few = mine.length <= 5;
  const bar = few ? mine : mine.filter((t) => t[4] || isHere(t));
  const more = few ? [] : mine.filter((t) => !bar.includes(t));
  const cls = (active: boolean) => `px-3 py-1.5 rounded-md text-sm whitespace-nowrap ${active ? "bg-primary text-primary-foreground font-semibold" : "text-muted-foreground hover:bg-muted"}`;
  return (
    <nav className="flex flex-wrap items-center gap-1 border-b pb-3" aria-label={label}>
      {bar.map(([to, en, ar, end]) => (
        <NavLink key={to} to={to} end={end} className={({ isActive }) => cls(isActive)}>{isRTL ? ar : en}</NavLink>
      ))}
      {more.length > 0 && (
        <DropdownMenu dir={isRTL ? "rtl" : "ltr"}>
          <DropdownMenuTrigger className={`${cls(false)} inline-flex items-center gap-1 border border-dashed`} data-testid="tabs-more">
            {isRTL ? `المزيد (${more.length})` : `More (${more.length})`}<ChevronDown className="h-3.5 w-3.5" />
          </DropdownMenuTrigger>
          <DropdownMenuContent align="start" className="min-w-52">
            {more.map(([to, en, ar]) => (
              <DropdownMenuItem key={to} onSelect={() => navigate(to)} className="cursor-pointer">{isRTL ? ar : en}</DropdownMenuItem>
            ))}
          </DropdownMenuContent>
        </DropdownMenu>
      )}
    </nav>
  );
}
