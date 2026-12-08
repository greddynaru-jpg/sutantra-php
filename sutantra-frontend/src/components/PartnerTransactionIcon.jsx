// Small inline icon set for Partner Transactions (no new icon dependency).

const PATHS = {
  view: ["M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6-10-6-10-6Z", "M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"],
  history: ["M3 12a9 9 0 1 0 3-6.7L3 8", "M3 3v5h5", "M12 7v5l3 2"],
  plus: ["M12 5v14", "M5 12h14"],
  approve: ["m5 12.5 4.5 4.5L19 7.5"],
  reject: ["M6 6l12 12", "M18 6 6 18"],
  cancel: ["M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18Z", "m6 6 12 12"],
  pay: ["M3 7h18v12H3z", "M3 11h18", "M7 15h4"],
  back: ["M15 18l-6-6 6-6"],
  calendar: ["M7 3v3", "M17 3v3", "M4 9h16", "M5 5h14a1 1 0 0 1 1 1v14H4V6a1 1 0 0 1 1-1Z"],
  search: ["M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14Z", "m20 20-3.5-3.5"],
  users: ["M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2", "M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z"],
};

export default function PartnerTransactionIcon({ name, size = 14 }) {
  const paths = PATHS[name] || PATHS.view;
  return (
    <svg
      className="ptx-icon"
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.8"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      {paths.map((d) => <path key={d} d={d} />)}
    </svg>
  );
}
