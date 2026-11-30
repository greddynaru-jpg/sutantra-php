import { useEffect, useState } from "react";
import { getAdminUsers } from "../../services/api";

/**
 * Picks an existing login account to link to a business profile.
 * The profile can deliberately exist without a login account.
 */
export default function UserLinkField({ value, onChange, hint }) {
  const [users, setUsers] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;

    getAdminUsers()
      .then((list) => {
        if (active) setUsers(Array.isArray(list) ? list : []);
      })
      .catch((loadError) => {
        if (active) setError(loadError.message || "Unable to load users.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, []);

  return (
    <label className="admin-label">
      Login account (optional)
      <select
        value={value ?? ""}
        onChange={(event) => onChange(event.target.value ? Number(event.target.value) : null)}
      >
        <option value="">No login account</option>
        {users.map((user) => (
          <option key={user.id} value={user.id}>
            {user.name || user.email} ({user.role})
          </option>
        ))}
      </select>
      {loading && <small>Loading users…</small>}
      {error && <small className="form-error">{error}</small>}
      {hint && <small>{hint}</small>}
    </label>
  );
}
