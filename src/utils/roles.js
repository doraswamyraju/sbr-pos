export const getStoredUser = () => {
  try {
    const raw = localStorage.getItem('pos_user');
    return raw ? JSON.parse(raw) : null;
  } catch {
    return null;
  }
};

export const isUserAdmin = (user) => {
  const resolved = user || getStoredUser();
  if (!resolved) return false;
  const role = (resolved.role ?? resolved.user_type ?? '').toString().toLowerCase();
  return !!resolved.is_admin || !!resolved.isAdmin || role.includes('admin') || role.includes('super');
};
