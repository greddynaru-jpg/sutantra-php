import { useEffect, useState } from "react";

function greetingForHour(hour) {
  if (hour >= 5 && hour < 12) return "Good morning";
  if (hour >= 12 && hour < 17) return "Good afternoon";
  return "Good evening";
}

function currentGreeting() {
  return greetingForHour(new Date().getHours());
}

/**
 * Local-time greeting followed by the authenticated user's name.
 * Recomputes periodically and when the tab becomes active again so the
 * greeting changes with the relevant time period while the app stays open.
 */
export default function UserGreeting({ name, className = "" }) {
  const [greeting, setGreeting] = useState(currentGreeting);

  useEffect(() => {
    function refreshGreeting() {
      setGreeting(currentGreeting());
    }

    const timer = window.setInterval(refreshGreeting, 60_000);
    window.addEventListener("focus", refreshGreeting);
    document.addEventListener("visibilitychange", refreshGreeting);

    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", refreshGreeting);
      document.removeEventListener("visibilitychange", refreshGreeting);
    };
  }, []);

  const displayName = typeof name === "string" ? name.trim() : "";
  const text = displayName ? `${greeting}, ${displayName}` : greeting;

  return <span className={className}>{text}</span>;
}
