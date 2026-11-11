module.exports = {
  content: ['./apply.html', './certificates/*.html'],
  // These state classes are added by inline JavaScript.
  safelist: ['hidden', 'invisible', 'text-red-600', 'text-green-600', 'max-w-2xl', 'max-w-4xl'],
  theme: {extend: {colors: {blue: {50:'#dfe9f6',500:'#104793',600:'#104793',700:'#103870'}}}}, plugins: []
};
