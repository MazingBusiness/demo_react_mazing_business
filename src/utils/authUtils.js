// Get loged user's info
export const getLoggedInUser = () => {
  const loginInfo = JSON.parse(localStorage.getItem("mazingBusinessLoginInfo"));
  return loginInfo || null;
};

export const isCashAndCarryBigUser = (userInfo) => {
  const user = userInfo?.user ?? userInfo?.data?.user ?? userInfo?.data ?? userInfo;
  return Number(user?.cash_and_carry) === 1
    && String(user?.cash_and_carry_type ?? "").trim().toLowerCase() === "big";
};

// Get loged user's auth
export const getAuthToken = () => {
  const loginInfo = JSON.parse(localStorage.getItem("mazingBusinessLoginInfo"));
  return loginInfo?.authorisation?.token || null;
};

// Get Warranty user's auth token
export const getWarrantyAuthToken = () => {
  return localStorage.getItem("warrantyToken") || null;
};
