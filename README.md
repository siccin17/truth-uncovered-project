# Truth-Uncovered-cse370_project-
This system refers to the public sector landscape dealing with corruption, antisocial activities, hazards, and reporting mechanisms

Opencourseware
tools used:
HTML CSS, Bootstrap PHP MySQL JavaScript

## Change Log

### Validations and Fixes for Report Submission
- Added checks for required fields (e.g., category_id, title, description) to prevent empty submissions.
- Implemented length validations: title (max 100 chars), description (max 1000 chars), incident_address (max 255 chars).
- Added existence check for category_id to ensure it references a valid category.
- Introduced geolocation validations: latitude between -90 and 90, longitude between -180 and 180.
- Fixed undefined function errors and data truncation issues.
- Enhanced error handling with user-friendly messages instead of raw database errors.
- Performed regression testing on CRUD operations and verified edge cases/boundary conditions.
