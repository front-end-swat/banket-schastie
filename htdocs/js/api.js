function apiUrl(route) {
  return '/api/index.php?route=' + encodeURIComponent(route.replace(/^\//, ''));
}
