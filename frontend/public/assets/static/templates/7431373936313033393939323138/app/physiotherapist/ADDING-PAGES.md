# Adding a page or feature

The site uses HTML fragments loaded by `index.html`.

1. Copy `_page-template.html` and rename the copy, for example `pricing.html`.
2. Edit the heading and content in the new file.
3. Add one entry to `PAGE_REGISTRY` in `index.html`, for example:

   ```js
   pricing: { label: 'Pricing', files: ['pricing.html'] },
   ```

Save and refresh `index.html`. The navigation is generated from `PAGE_REGISTRY`.

For a feature on the home page, add its fragment filename to the `home.files` list instead. Fragments load with `fetch`, so open the site through a local web server or hosted URL rather than directly as a `file://` page.
