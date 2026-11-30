import { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";

/**
 * Icon-only action cell for the Partner Expenses list and details view.
 *
 * Scoped to this one section: the `expn-*` classes and the tooltip are owned by
 * this component, so no other finance or People Management screen is affected.
 * Permissions come from the authenticated backend payload; this component only
 * renders what the server says the current partner may do.
 */

export const EXPENSE_ACTION_STYLES = `
.expn-actions { display:flex; flex-wrap:wrap; gap:8px; justify-content:flex-end; }
.expn-btn { display:grid; place-items:center; width:44px; height:44px; padding:0; border:1px solid #e6eaf1; border-radius:12px; background:#fff; color:#3b5bdb; cursor:pointer; transition:background .15s ease, border-color .15s ease; }
.expn-btn:hover { background:#eef2ff; border-color:#c7d2fe; }
.expn-btn:focus-visible { outline:2px solid #3b5bdb; outline-offset:2px; }
.expn-btn.is-good { color:#0f9960; }
.expn-btn.is-good:hover { background:#eefbf4; border-color:#b7e9d1; }
.expn-btn.is-warn { color:#b45309; }
.expn-btn.is-warn:hover { background:#fff4e5; border-color:#fcd9a8; }
.expn-btn.is-neutral { color:#475467; }
.expn-btn.is-neutral:hover { background:#f5f7fb; border-color:#d0d5dd; }
.expn-btn:disabled { opacity:.55; cursor:not-allowed; }
.expn-tip { position:fixed; z-index:2147483647; transform:translate(-50%,-100%); background:#172033; color:#fff; border-radius:7px; padding:6px 9px; font-size:11px; font-weight:600; line-height:1.25; white-space:nowrap; pointer-events:none; box-shadow:0 6px 18px rgba(15,23,42,.24); }
.expn-tip.is-below { transform:translate(-50%,0); }
.expn-tip::after { content:""; position:absolute; left:50%; bottom:-5px; width:8px; height:8px; background:#172033; transform:translateX(-50%) rotate(45deg); }
.expn-tip.is-below::after { bottom:auto; top:-5px; }
`;

function Icon({ name, size = 17 }) {
  const common = {
    width: size,
    height: size,
    viewBox: "0 0 24 24",
    fill: "none",
    stroke: "currentColor",
    strokeWidth: 1.8,
    strokeLinecap: "round",
    strokeLinejoin: "round",
    "aria-hidden": true
  };

  switch (name) {
    case "view":
      return (
        <svg {...common}>
          <path d="M2.5 12s3.5-6.5 9.5-6.5S21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12Z" />
          <circle cx="12" cy="12" r="2.6" />
        </svg>
      );
    case "check":
      return <svg {...common}><circle cx="12" cy="12" r="9" /><path d="m8.5 12 2.5 2.5 4.5-5" /></svg>;
    case "reject":
      return <svg {...common}><circle cx="12" cy="12" r="9" /><path d="m9 9 6 6M15 9l-6 6" /></svg>;
    case "settle":
      return <svg {...common}><rect x="2.5" y="6" width="19" height="12" rx="2.5" /><path d="M2.5 10h19M6 14.5h4" /></svg>;
    case "undo":
      return <svg {...common}><path d="M3 11a9 9 0 1 1 2.6 6.4" /><path d="M3 5v6h6" /></svg>;
    case "cancel":
      return <svg {...common}><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3" /></svg>;
    default:
      return null;
  }
}

export default function ExpenseActions({
  expense,
  busy,
  onView,
  onApprove,
  onReject,
  onSettle,
  onReverse,
  onCancel,
  canManageSettlements = false
}) {
  const [tip, setTip] = useState(null);
  const tipTimer = useRef(null);
  const tipHideTimer = useRef(null);

  useEffect(() => {
    const hide = () => setTip(null);
    window.addEventListener("scroll", hide, true);
    window.addEventListener("resize", hide);
    return () => {
      window.removeEventListener("scroll", hide, true);
      window.removeEventListener("resize", hide);
      clearTimeout(tipTimer.current);
      clearTimeout(tipHideTimer.current);
    };
  }, []);

  function scheduleTip(label, event, delay = 220) {
    clearTimeout(tipTimer.current);
    clearTimeout(tipHideTimer.current);
    const rect = event.currentTarget.getBoundingClientRect();
    tipTimer.current = setTimeout(() => {
      const below = rect.top < 52;
      setTip({
        label,
        left: Math.min(Math.max(rect.left + rect.width / 2, 72), window.innerWidth - 72),
        top: below ? rect.bottom + 8 : rect.top - 8,
        below
      });
    }, delay);
  }

  function hideTip() {
    clearTimeout(tipTimer.current);
    clearTimeout(tipHideTimer.current);
    setTip(null);
  }

  function queueTipHide() {
    clearTimeout(tipHideTimer.current);
    tipHideTimer.current = setTimeout(() => setTip(null), 1400);
  }

  function tipProps(label) {
    return {
      onMouseEnter: (event) => scheduleTip(label, event),
      onMouseLeave: hideTip,
      onFocus: (event) => scheduleTip(label, event, 120),
      onBlur: hideTip,
      onTouchStart: (event) => scheduleTip(label, event, 0),
      onTouchEnd: queueTipHide
    };
  }

  const actions = [];

  if (typeof onView === "function") {
    actions.push({
      key: "view",
      label: "View expense details",
      icon: "view",
      tone: "is-neutral",
      run: onView
    });
  }

  // The server grants these flags only to the other active partner's
  // authenticated session; WhatsApp never carries decision authority.
  if (expense.canApproveOrReject) {
    actions.push({
      key: "approve",
      label: "Approve expense",
      icon: "check",
      tone: "is-good",
      run: onApprove
    });
    actions.push({
      key: "reject",
      label: "Reject expense",
      icon: "reject",
      tone: "is-warn",
      run: onReject
    });
  }

  if (expense.canCancel) {
    actions.push({
      key: "cancel",
      label: "Cancel expense",
      icon: "cancel",
      tone: "is-warn",
      run: onCancel
    });
  }

  // Settlement is a separate finance operation. It remains available to the
  // existing administrator workflow, not as a partner approval action.
  if (canManageSettlements && expense.canSettle) {
    actions.push({ key: "settle", label: "Settle expense", icon: "settle", tone: "", run: onSettle });
  }
  if (canManageSettlements && (expense.settlements || []).some((settlement) => !settlement.reversedAt)) {
    actions.push({ key: "undo", label: "Undo settlement", icon: "undo", tone: "is-warn", run: onReverse });
  }

  if (actions.length === 0) return <span className="fin-muted">—</span>;

  return (
    <>
      {tip && createPortal(
        <div
          className={`expn-tip${tip.below ? " is-below" : ""}`}
          style={{ left: tip.left, top: tip.top }}
          role="tooltip"
        >
          {tip.label}
        </div>,
        document.body
      )}
      <div className="expn-actions">
        {actions.map((action) => (
          <button
            key={action.key}
            className={`expn-btn ${action.tone}`}
            type="button"
            aria-label={action.label}
            title={action.label}
            disabled={busy || action.disabled === true}
            {...tipProps(action.label)}
            onClick={() => {
              if (action.disabled === true) return;
              hideTip();
              action.run();
            }}
          >
            <Icon name={action.icon} />
          </button>
        ))}
      </div>
    </>
  );
}
