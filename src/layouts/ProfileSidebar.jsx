import React, { useEffect, useState } from "react";
import { NavLink, useLocation, useNavigate  } from "react-router-dom";
import { FaMedal } from "react-icons/fa6";
import defaultUserImage from "../assets/images/pic2.png";
import icon1 from "../assets/icons/sidemenuIcon1.svg";
import icon2 from "../assets/icons/sidemenuIcon2.svg";
import icon3 from "../assets/icons/sidemenuIcon3.svg";
import icon4 from "../assets/icons/sidemenuIcon4.svg";
import icon5 from "../assets/icons/sidemenuIcon5.svg";
import icon6 from "../assets/icons/sidemenuIcon6.svg";
import icon7 from "../assets/icons/sidemenuIcon7.svg";
import icon8 from "../assets/icons/sidemenuIcon8.svg";
import icon9 from "../assets/icons/sidemenuIcon9.svg";
import icon10 from "../assets/icons/pre-arrival-items-icon.svg";

import { getLoggedInUser } from "../utils/authUtils";
import { userDetails } from "../api/apiRequest";
import { API_BASE_URL } from "../app_url";

const ProfileSidebar = () => {
  const navigate = useNavigate();
  const location = useLocation();
  const currentPath = location.pathname;
  const [user, setUser] = useState(getLoggedInUser());
  const isCashAndCarryCustomer = Number(
    user?.cash_and_carry ?? user?.user?.cash_and_carry ?? user?.data?.user?.cash_and_carry ?? user?.data?.cash_and_carry
  ) === 1;

  useEffect(() => {
    const loadUser = async () => {
      try {
        const response = await userDetails();
        const currentUser = response?.data?.userDetails
          ?? response?.data?.user
          ?? response?.userDetails
          ?? response?.user
          ?? response?.data
          ?? response;

        if (currentUser) {
          setUser((existingUser) => ({ ...existingUser, ...currentUser }));
        }
      } catch (error) {
        console.error("Failed to load sidebar user details:", error);
      }
    };

    const handleProfileUpdated = (event) => {
      if (event.detail) {
        setUser((existingUser) => ({ ...existingUser, ...event.detail }));
      } else {
        loadUser();
      }
    };

    loadUser();
    window.addEventListener("user-profile-updated", handleProfileUpdated);

    return () =>
      window.removeEventListener("user-profile-updated", handleProfileUpdated);
  }, []);
  // console.log("✅ Logged In User:", user);

  // ✅ Define aliases: key = currentPath, value = base route to activate
  const routeAliases = {
    "/profileOrderDetails": "/profileOrder",
  };

  // Handle Logout
  // const handleLogout = () => {
  //   localStorage.removeItem("mazingBusinessLoginInfo"); // Clear token
  //   localStorage.removeItem("mazingBusinessStaffId"); // Clear token
  //   navigate("/login"); // Redirect to login
  // };

  const handleLogout = async () => {
      try {
          const loginInfo = JSON.parse(
              localStorage.getItem("mazingBusinessLoginInfo") || "{}"
          );

          const token =
              loginInfo?.authorisation?.token ||
              loginInfo?.token ||
              "";

          await fetch(`${API_BASE_URL}user/logout`, {
              method: "POST",

              headers: {
                  "Content-Type": "application/json",
                  "Accept": "application/json",
                  ...(token
                      ? {
                            Authorization: `Bearer ${token}`,
                        }
                      : {}),
              },

              credentials: "include",
          });
      } catch (error) {
          console.error("Logout API failed:", error);
      } finally {
          localStorage.removeItem("mazingBusinessLoginInfo");
          localStorage.removeItem("mazingBusinessStaffId");
          localStorage.removeItem("mazingBusinessStaffUserTitle");

          navigate("/login");
      }
  };

  // Get the active path from aliases, or fallback to current path
  const resolvedPath = routeAliases[currentPath] || currentPath;

  const profileImage = user?.avatar_original
    ? user.avatar_original.replace(
        "/mazing_business_react/user_profile_pic/",
        "/mazing_business_react/public/user_profile_pic/"
      )
    : defaultUserImage;

  // Helper function to determine active route
  const isActive = (targetPath) => resolvedPath === targetPath;

  return (
    <aside className="profile-sidebar">
      <div className="profile-card">
        <div className="user-image-wrap">
          <img
            src={profileImage}
            alt="User"
            className="user-image"
            onError={(event) => {
              event.currentTarget.onerror = null;
              event.currentTarget.src = defaultUserImage;
            }}
          />
          {(user?.gold_user?.status === true || Number(user?.gold_user?.status) === 1) && (
            <span className="gold-user-badge">
              <FaMedal aria-hidden="true" />
              GOLD
            </span>
          )}
        </div>
        <div className="user-info">
          <h3>{user?.name || user?.first_name || "Guest User"}</h3>
          <p className="party-code">
            Party Code: <span>{user?.party_code || ""}</span>
          </p>
          <p className="user-phone">{user?.phone || ""}</p>
        </div>
      </div>

      <nav className="sidebar-menu">
        <NavLink
          to="/profile-dashbord"
          className={`sidebar-menu-item ${
            isActive("/profile-dashbord") ? "active" : ""
          }`}
        >
          <span className="menu-icon">
            <img src={icon1} alt="Dashboard" />
          </span>
          <span className="menu-title">Dashboard</span>
        </NavLink>

        {(user?.is_active_gold_user === true || Number(user?.is_active_gold_user) === 1 || user?.gold_user?.status === true || Number(user?.gold_user?.status) === 1) && (
          <NavLink
            to="/gold-user-dashboard"
            className={`sidebar-menu-item gold-dashboard-menu-item ${
              isActive("/gold-user-dashboard") ? "active" : ""
            }`}
          >
            <span className="menu-icon gold-menu-icon"><FaMedal aria-hidden="true" /></span>
            <span className="menu-title">Gold Dashboard</span>
          </NavLink>
        )}

        <NavLink
          to="/profile-order"
          className={`sidebar-menu-item ${
            isActive("/profile-order") ? "active" : ""
          }`}
        >
          <span className="menu-icon">
            <img src={icon2} alt="My Order" />
          </span>
          <span className="menu-title">My Order</span>
        </NavLink>
        <NavLink to="/statement"
          className={`sidebar-menu-item ${
            isActive("/statement") ? "active" : ""
          }`}
        >
          <span className="menu-icon">
            <img src={icon4} alt="Statement" />
          </span>
          <span className="menu-title">Statement</span>
        </NavLink>

        {!isCashAndCarryCustomer && (
          <NavLink to="/mcoin-statement"
            className={`sidebar-menu-item ${
              isActive("/mcoin-statement") ? "active" : ""
            }`}
          >
            <span className="menu-icon">
              <img src={icon4} alt="Statement" />
            </span>
            <span className="menu-title">Mcoin Statement</span>
          </NavLink>
        )}
        <NavLink
          to="/manage-profile"
          className={`sidebar-menu-item ${
            isActive("/manage-profile") ? "active" : ""
          }`}
        >
          <span className="menu-icon">
            <img src={icon3} alt="Manage Profile" />
          </span>
          <span className="menu-title">Manage Profile</span>
        </NavLink>
         
        <NavLink
          to="/wishlist"
          className={`sidebar-menu-item ${
            isActive("/wishlist") ? "active" : ""
          }`}
        >
          <span className="menu-icon">
            <img src={icon6} alt="Wishlist" />
          </span>
          <span className="menu-title">Wishlist</span>
        </NavLink>
        <NavLink
          to="/support-tickets"
          className={`sidebar-menu-item ${
            isActive("/support-tickets") ? "active" : ""
          }`}
        >
          <span className="menu-icon">
            <img src={icon7} alt="Support Ticket" />
          </span>
          <span className="menu-title">Support Ticket</span>
        </NavLink>
        <NavLink
          to="/pre-arrival"
          className={`sidebar-menu-item ${isActive("/pre-arrival") ? "active" : ""}`}
        >
          <span className="menu-icon">
            <img src={icon10} alt="Pre-Arrival" />
          </span>
          <span className="menu-title">Pre-Arrival</span>
        </NavLink>
        {/* <NavLink
          to="/rewards"
          className={`sidebar-menu-item ${
            isActive("/rewards") ? "active" : ""
          }`}
        >
          <span className="menu-icon">
            <img src={icon5} alt="Rewards" />
          </span>
          <span className="menu-title">Rewards</span>
        </NavLink>

        <NavLink
          to="/wallet"
          className={`sidebar-menu-item ${isActive("/wallet") ? "active" : ""}`}
        >
          <span className="menu-icon">
            <img src={icon8} alt="Wallet" />
          </span>
          <span className="menu-title">My Wallet</span>
        </NavLink> */}
      </nav>

      <div className="logout-section">
        <button style={{ cursor: "pointer" }} className="logout-btn" onClick={handleLogout}>
          <span className="menu-icon">
            <img src={icon9} alt="Logout" />
          </span>
          Logout
        </button>
      </div>
    </aside>
  );
};

export default ProfileSidebar;
