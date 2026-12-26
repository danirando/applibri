import { useEffect, useId, useState } from "react";
import { NavLink, useNavigate, useNavigation } from "react-router";
import "./Header.css";

interface BookSuggestion {
  title: string;
  author_names: string[];
}

function SearchForm({
  className,
  autoFocus,
  isSearching,
  onSearch,
}: {
  className: string;
  autoFocus?: boolean;
  isSearching: boolean;
  onSearch: (query: string) => void;
}) {
  const [query, setQuery] = useState("");
  const [suggestions, setSuggestions] = useState<BookSuggestion[]>([]);
  const [activeIndex, setActiveIndex] = useState(-1);
  const [isFocused, setIsFocused] = useState(false);
  const [isLoadingSuggestions, setIsLoadingSuggestions] = useState(false);
  const [hasLoadedSuggestions, setHasLoadedSuggestions] = useState(false);
  const [suggestionError, setSuggestionError] = useState(false);
  const listId = useId();
  const showPanel =
    isFocused &&
    query.trim().length >= 2 &&
    (isLoadingSuggestions ||
      hasLoadedSuggestions ||
      suggestionError ||
      suggestions.length > 0);

  useEffect(() => {
    const trimmedQuery = query.trim();
    if (trimmedQuery.length < 2) {
      setSuggestions([]);
      setIsLoadingSuggestions(false);
      setHasLoadedSuggestions(false);
      setSuggestionError(false);
      setActiveIndex(-1);
      return;
    }

    const controller = new AbortController();
    let isCurrentRequest = true;
    setSuggestions([]);
    setIsLoadingSuggestions(false);
    setHasLoadedSuggestions(false);
    setSuggestionError(false);
    const timeout = window.setTimeout(async () => {
      setIsLoadingSuggestions(true);

      try {
        const response = await fetch(
          `${import.meta.env.VITE_API_URL}/books/suggestions?q=${encodeURIComponent(trimmedQuery)}`,
          { signal: controller.signal },
        );
        if (!response.ok) {
          throw new Error(`Suggestions request failed: ${response.status}`);
        }

        const result: { suggestions: BookSuggestion[] } = await response.json();
        if (!Array.isArray(result.suggestions)) {
          throw new Error("Suggestions response has an invalid shape");
        }

        if (isCurrentRequest) {
          setSuggestions(result.suggestions);
          setActiveIndex(-1);
          setHasLoadedSuggestions(true);
        }
      } catch {
        if (isCurrentRequest && !controller.signal.aborted) {
          setSuggestions([]);
          setHasLoadedSuggestions(true);
          setSuggestionError(true);
        }
      } finally {
        if (isCurrentRequest && !controller.signal.aborted) {
          setIsLoadingSuggestions(false);
        }
      }
    }, 250);

    return () => {
      isCurrentRequest = false;
      window.clearTimeout(timeout);
      controller.abort();
    };
  }, [query]);

  function chooseSuggestion(suggestion: BookSuggestion) {
    setIsFocused(false);
    setSuggestions([]);
    setActiveIndex(-1);
    setHasLoadedSuggestions(false);
    setSuggestionError(false);
    onSearch(suggestion.title);
  }

  function handleSubmit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const trimmedQuery = query.trim();
    if (trimmedQuery) {
      onSearch(trimmedQuery);
    }
  }

  function handleKeyDown(event: React.KeyboardEvent<HTMLInputElement>) {
    if (suggestions.length === 0) {
      if (event.key === "Escape") {
        setIsFocused(false);
      }
      return;
    }

    if (event.key === "ArrowDown") {
      event.preventDefault();
      setActiveIndex((index) => (index + 1) % suggestions.length);
    } else if (event.key === "ArrowUp") {
      event.preventDefault();
      setActiveIndex((index) =>
        index <= 0 ? suggestions.length - 1 : index - 1,
      );
    } else if (event.key === "Enter" && activeIndex >= 0) {
      event.preventDefault();
      chooseSuggestion(suggestions[activeIndex]);
    } else if (event.key === "Escape") {
      setIsFocused(false);
      setActiveIndex(-1);
    }
  }

  return (
    <form onSubmit={handleSubmit} className={className}>
      <div className="header-search-field">
        <input
          type="text"
          name="q"
          placeholder="Cerca libri o autori..."
          className="header-input"
          value={query}
          autoFocus={autoFocus}
          autoComplete="off"
          aria-label="Cerca libri o autori"
          aria-autocomplete="list"
          aria-expanded={showPanel && suggestions.length > 0}
          aria-controls={showPanel && suggestions.length > 0 ? listId : undefined}
          aria-activedescendant={
            activeIndex >= 0 ? `${listId}-option-${activeIndex}` : undefined
          }
          aria-busy={isLoadingSuggestions}
          onChange={(event) => {
            setQuery(event.target.value);
            setSuggestions([]);
            setIsLoadingSuggestions(false);
            setHasLoadedSuggestions(false);
            setSuggestionError(false);
            setActiveIndex(-1);
          }}
          onFocus={() => setIsFocused(true)}
          onBlur={() => {
            setIsFocused(false);
            setActiveIndex(-1);
          }}
          onKeyDown={handleKeyDown}
        />
        {showPanel && (
          <div className="header-suggestions-panel">
            {suggestions.length > 0 && (
              <div
                id={listId}
                className="header-suggestions-list"
                role="listbox"
                aria-label="Suggerimenti di ricerca">
                {suggestions.map((suggestion, index) => (
                  <div
                    key={`${suggestion.title}-${index}`}
                    id={`${listId}-option-${index}`}
                    className="header-suggestion-option"
                    role="option"
                    aria-selected={activeIndex === index}
                    onMouseDown={(event) => event.preventDefault()}
                    onClick={() => chooseSuggestion(suggestion)}>
                    <span className="header-suggestion-title">
                      {suggestion.title}
                    </span>
                    {suggestion.author_names.length > 0 && (
                      <span className="header-suggestion-author">
                        {suggestion.author_names.join(", ")}
                      </span>
                    )}
                  </div>
                ))}
              </div>
            )}
            {isLoadingSuggestions && (
              <p className="header-suggestions-status" role="status">
                Cerco suggerimenti...
              </p>
            )}
            {suggestionError && (
              <p className="header-suggestions-status" role="alert">
                Suggerimenti non disponibili. Riprova tra poco.
              </p>
            )}
            {!isLoadingSuggestions &&
              !suggestionError &&
              suggestions.length === 0 && (
                <p className="header-suggestions-status" role="status">
                  Nessun suggerimento trovato.
                </p>
              )}
          </div>
        )}
      </div>
      <button
        type="submit"
        disabled={isSearching}
        className="header-search-button">
        {isSearching ? <span className="header-spinner" /> : "Cerca"}
      </button>
    </form>
  );
}

export function Header() {
  const [showSearch, setShowSearch] = useState(false);
  const navigate = useNavigate();
  const navigation = useNavigation();

  const isSearching =
    navigation.state === "loading" &&
    navigation.location?.pathname === "/search";

  function handleSearch(query: string) {
    setShowSearch(false);
    navigate(`/search?q=${encodeURIComponent(query)}`);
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

        <SearchForm
          className="header-search-desktop"
          isSearching={isSearching}
          onSearch={handleSearch}
        />

        <button
          type="button"
          onClick={() => setShowSearch((visible) => !visible)}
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

      {showSearch && (
        <SearchForm
          className="header-search-mobile"
          autoFocus
          isSearching={isSearching}
          onSearch={handleSearch}
        />
      )}
    </header>
  );
}
