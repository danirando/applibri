import { useState } from "react";
import { NavLink, useNavigate, useNavigation } from "react-router";
import "./Header.css";

export function Header() {
  const [showSearch, setShowSearch] = useState(false);
  const navigate = useNavigate();
  const navigation = useNavigation();

  const isSearching =
    navigation.state === "loading" &&
    navigation.location?.pathname === "/search";

  function handleSubmit(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const formData = new FormData(e.currentTarget);
    const q = formData.get("q")?.toString().trim();
    if (q) {
      navigate(`/search?q=${encodeURIComponent(q)}`);
    }
  }

  return (
    <header className="header">
      <div className="header-inner">
        <nav className="header-links" aria-label="Navigazione principale">
          <NavLink to="/" end className="header-brand">
            applibri
          </NavLink>
          <span className="header-separator" aria-hidden="true" />
          <NavLink to="/news" className="header-news">
            news
          </NavLink>
        </nav>

        {/* Search bar: always visible from sm: up */}
        <form onSubmit={handleSubmit} className="header-search-desktop">
          <input
            type="text"
            name="q"
            placeholder="Cerca libri o autori..."
            className="header-input"
            autoComplete="off"
          />
          <button
            type="submit"
            disabled={isSearching}
            className="header-search-button">
            {isSearching ? <span className="header-spinner" /> : "Cerca"}
          </button>
        </form>

        {/* Search icon toggle: mobile only */}
        <button
          type="button"
          onClick={() => setShowSearch((v) => !v)}
          className="header-search-toggle"
          aria-label="Cerca">
          <svg
            xmlns="http://www.w3.org/2000/svg"
            width="20"
            height="20"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2">
            <circle cx="11" cy="11" r="8" />
            <path d="m21 21-4.35-4.35" />
          </svg>
        </button>
      </div>

      {/* Expanded search bar: mobile only, toggled */}
      {showSearch && (
        <form onSubmit={handleSubmit} className="header-search-mobile">
          <input
            type="text"
            name="q"
            placeholder="Cerca libri o autori..."
            className="header-input"
            autoFocus
            autoComplete="off"
          />
          <button
            type="submit"
            disabled={isSearching}
            className="header-search-button">
            {isSearching ? <span className="header-spinner" /> : "Cerca"}
          </button>
        </form>
      )}
    </header>
  );
}
