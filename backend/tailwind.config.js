/** @type {import('tailwindcss').Config} */
export default {
  content: [
    "./resources/**/*.blade.php",
    "./resources/**/*.js",
    "./resources/**/*.vue",
    "./resources/**/*.tsx",
    "./resources/**/*.jsx",
  ],
  theme: {
    extend: {
      colors: {
        "co-canvas": "var(--co-canvas)",
        "co-sidebar": "var(--co-sidebar)",
        "co-surface": "var(--co-surface)",
        "co-surface-2": "var(--co-surface-2)",
        "co-line": "var(--co-line)",
        "co-brand": "var(--co-brand)",
        "co-brand-strong": "var(--co-brand-strong)",
        "co-cyan": "var(--co-cyan)",
        "co-green": "var(--co-green)",
        "co-warning": "var(--co-warning)",
        "co-danger": "var(--co-danger)",
        "co-violet": "var(--co-violet)",
      },
    },
  },
  plugins: [],
}
