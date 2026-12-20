- Personalized on-site content blocks (recommendations) now show each logged-in customer their
  own products on cached pages. Before, everyone saw the guest version behind Varnish or the
  built-in page cache. The page stays cached; logged-in customers load their part with one small
  request, and guests make no extra request.
