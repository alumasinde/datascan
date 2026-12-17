/** Tailwind build for Kenya Voter Explorer. Only classes used in templates and app.js are kept. */
module.exports = {
  content: ['./templates/**/*.twig', './public/assets/js/**/*.js', './src/**/*.php'],
  theme: {
    extend: {
      colors: {
        navy: { 950: '#071430', 900: '#0b1f44', 800: '#12295a', 700: '#1a3672', 600: '#24468f' },
        brand: { 50: '#eef4ff', 100: '#dbe7ff', 200: '#b9d0ff', 300: '#8ab0fb', 400: '#5a8af2', 500: '#2f68e6', 600: '#1d55d4', 700: '#1844ad', 800: '#193a8a', 900: '#1a336e' },
        gold: { 50: '#fff8e6', 100: '#fdecc0', 300: '#f6cf61', 400: '#f2bd36', 500: '#e8a815', 600: '#c98b0c', 700: '#a36d0a', 800: '#7f5409' },
        youth: { 50: '#f3edff', 100: '#e7dcff', 500: '#6d3ad6', 600: '#5b2bbf', 700: '#4b22a0' },
        female: { 50: '#fff0f6', 100: '#ffe0ee', 500: '#ec4899', 600: '#d93184', 700: '#b4236b' },
        male: { 50: '#ebf3ff', 100: '#d6e6ff', 500: '#1d6ae5', 600: '#1856c2', 700: '#16479c' },
      },
      fontFamily: {
        sans: ['Inter', 'ui-sans-serif', 'system-ui', '-apple-system', 'Segoe UI', 'Roboto', 'Helvetica Neue', 'Arial', 'sans-serif'],
      },
      boxShadow: { card: '0 1px 2px rgba(11,31,68,.06), 0 4px 14px rgba(11,31,68,.06)' },
    },
  },
  plugins: [],
};
