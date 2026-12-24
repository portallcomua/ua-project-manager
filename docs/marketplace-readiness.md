# Marketplace readiness and package builds

UA Project Manager provides a preflight checklist and server-side ZIP packaging for registered GitHub projects.

## Supported outputs

- WordPress.org: generated only for projects classified as WordPress products.
- Envato Market / CodeCanyon: source package for manual author submission.
- TemplateMonster: source package for manual author submission.

The builder downloads the selected GitHub branch and creates ZIP artifacts in the WordPress uploads directory. It excludes Git metadata, GitHub workflow files, Node dependencies, environment files and transient logs. WordPress.org packages additionally omit common development/test folders and design-source files.

## Important limits

A generated ZIP is a packaging result, not marketplace approval or a guarantee of compliance. Before submission, maintainers must still verify the product's actual functionality, security, licenses, third-party notices, screenshots, demo, documentation, marketplace-specific policies, and installation/update behavior. The readiness score is a checklist aid, not a certification.

Private GitHub repositories require a token configured in UA Project Manager. Server-side ZIP generation requires PHP's ZipArchive extension and writable WordPress uploads storage.

## Project types

Project types are stored centrally in the `uapm_project_types` option. New types entered from a project form are added to the shared registry and become available to subsequent projects.
