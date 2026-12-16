# <img alt="FlexForm" width="200" src="FlexForm-logo.png">
MW1.43 branch

FlexForm is an enhanced HTML5 rendering engine.

It renders HTML5 form elements and allows to edit or create a page or multiple pages with one form.

Version 2 has changes in its config. So upgrading to version 2 means adjusting your local settings.

Version 1 was a complete rewrite and stripped down version from the previous WSForm.

## Installation

Grab in instance from https://github.com/Open-CSP/FlexForm Create a "FlexForm" folder in your Wiki extensions
folder and extract the files there.

Or install using Composer. Read more here: https://www.mediawiki.org/wiki/Composer/For_extensions

The Composer required name is: open-csp/flex-form

If you are not installing FlexForm using composer, then you still need to run ```php composer --update``` inside extensions/Flex-Form

```
composer require open-csp/flex-form
```
---

## Setup

You can tweak FlexForm to an extent in your Localsettings.php

```php
$wgFlexFormConfig['secure']                                        = true; //( default is true ). Will render form that make no sense when inspected in the browser
$wgFlexFormConfig['sec_key']                                       = ""; // A salt key for encryption. Used together with "secure" option. Must be set when using multiple instances of a wiki
$wgFlexFormConfig['auto_save_interval']                            = 30000; // defaults to 3 minutes.
$wgFlexFormConfig['auto_save_after_change']                        = 3000; // defaults to 3 seconds after last change
$wgFlexFormConfig['auto_save_btn_on']                              = 'Autosave on'; // Text on the autosave button to toggle on.
$wgFlexFormConfig['auto_save_btn_off']                             = 'Autosave off';// Text on the autosave button to toggle off.
$wgFlexFormConfig['FlexFormDefaultTheme']                          = "Plain"; // Currently the only form
$wgFlexFormConfig['rc_site_key']                                   = ""; // reCaptcha site key
$wgFlexFormConfig['rc_secret_key']                                 = ""; // reCaptcha secret key
$wgFlexFormConfig['file_temp_path']                                = ""; // When using image upload conversion, we need a place to temporarily store images.
$wgFlexFormConfig['can_create_user']                               = false; // If FlexForm is allowed to create new users
$wgFlexFormConfig['filter_input_tags']                             = false; // Defaults to false. Will filter all parser arguments to plain text, except value parameters. Will also disallow onClick and onFocus parameter. This feature will most likely be removed in future updates.
$wgFlexFormConfig['allowedGroups']                                 = ["sysop","moderator"]; // Defaults to sysop. Only a user in the allowedGroups is able to edit pages with a FlexForm in the source.
$wgFlexFormConfig['renderonlyapprovedforms']                       = true; // Defaults to true. When a user in the allowedGroups creates a form it will become valid and will be rendered. Someone not in the allowedGroups can create a form and save it, but it will never be rendered until a user from the allowedGroups will edit and re-save the page. Only then will a form become valid. The message "FORM CANNOT BE RENDERED, NOT VALIDATED" will be shown instead of the form when it is invalid.
$wgFlexFormConfig['renderi18nErrorInsteadofImageForApprovedForms'] = false; // When a form is invalid, an invalid image will be rendered instead of the form. Set to true to render i18n invalid message.
$wgFlexFormConfig['userscaneditallpages']                          = false; // Defaults to false. This differs from FlexForm before 2.0. FlexForm will now honor the UserCan functions in MediaWiki. If a form edits or creates a page a user has no rights to, the form will fail.
$wgFlexFormConfig['hideEdit']                                      = true; // Defaults to true. If a user is not in the allowedGroups then hide edit and editsource menu items for any page containing a FlexForm form.
$wgFlexFormConfig['create-seo-titles']                             = true; // Defaults to false. Will filter any user input on creating a new page to be SEO friendly.
$wgFlexFormConfig['pandoc-install-path']                           = ''; // If you want to use a different Pandoc version than the one installed on the server by default
$wgFlexFormConfig['pandoc-convert-to'][]                           = 'mediawiki'; // defaults to MediaWiki, but you can add more
$wgFlexFormConfig['pandoc-convert-from'][]                         = 'docx'; // defaults to docx, but you can add more
$wgFlexFormConfig['pandoc-allow-additional-arguments']             = ""; // add additional Pandoc arguments to a convert
$wgFlexFormConfig['forceNullEdit']                                 = true; // Default to true for backwards compatibility
$wgFlexFormConfig['allowFlexFormOpenAPI']                          = false; // As of version 2.7.1: This will enable FlexFormOpenAPI, making it possible to use API 'CanUserBeCreated' which does not require read-rights.
$wgFlexFormConfig['loadScriptPath']                                = ""; // Defaults to what is described by the loadscript form argument. When you change it do a different folder, then loadScript argument will be looking in this folder for its JavaScript file to load with the Form.
$wgFlexFormConfig['use_mediawiki_mail_settings']                   = false; // As of version 2.7.1:  When sending email, should we use MediaWiki mail settings (defaults to false)? If set to true: when MediaWiki wgSMTP is set, FlexForm will use those settings, if they are not set, FlexForm will not use SMTP.
$wgFlexFormConfig['use_smtp']                                      = false; // when sending email, should we use separate smtp ?
$wgFlexFormConfig['smtp_host']                                     = "";
$wgFlexFormConfig['smtp_authentication']                           = true;
$wgFlexFormConfig['smtp_username']                                 = "";
$wgFlexFormConfig['smtp_password']                                 = "";
$wgFlexFormConfig['smtp_secure']                                   = "TLS";
$wgFlexFormConfig['smtp_port']                                     = 587;
```

---

Add the following line at the end of your LocalSettings.php to enable the extension :

```php
wfLoadExtension( 'FlexForm' );
```

---

Run the [update script](https://www.mediawiki.org/wiki/Manual:Update.php) which will automatically create the necessary database tables that this extension needs.

Navigate to Special:Version on your wiki to verify that the extension is successfully installed.

---


#### Migrate from version 1.x to 2.0
Please notice the changes in the config settings.
Also, by default, the setting renderonlyapprovedforms will be true. Meaning that once you install FlexForm v2.0 all your 
existing FlexForm forms in your wiki will be shown as unvalidated. 
Visit this documentation page https://www.open-csp.org/DevOps:Doc/FlexForm/2.0/Validated_Forms to read how to solve this easily.

## Docs

Visit : https://www.open-csp.org/DevOps:Doc/FlexForm

### Changelog
* 2.20.0: Rewrite JSON Schema form renderer
* 2.12.0: Added image extraction to Excel mapping. Stricter MediaWiki core file upload verification. Note:Test uploads and check `$wgFileExtensions` before upgrading!
* 2.11.1: Upped security standards
* 2.11.0: Expanded Excel import. More information can be found in the Docs
* 2.10.5: BugFix Edit function
* 2.10.4: Fix Excel convert to be allowed as default conversion
* 2.10.3: Fix custom add row button in instances
* 2.10.2: Stricter rules for mail attachments. See mail documentation
* 2.10.1: _edit now throws an error when you want to edit a new page
* 2.10.0: Added support for Semantic MediaWiki 7.x. Added support for multiple email commands per form.
* 2.9.5 : Brought old recaptcha V2 handling up-to-date 
* 2.9.4 : Add Honeypot as form argument
* 2.9.3 : Added more attribute support for html elements. Added extra Trumbo options for rendering
* 2.9.2 : Hide Trumbo textarea till editor is ready.
* 2.9.1 : Allow role and full aria tags on form and elements
* 2.9.0 : Added TrumboWyg as an editor for textareas. Added Pandoc --filter option to add filter other than the lua filter option
* 2.8.2 : Have show-on-select work with radiobuttons when they have no trigger
* 2.8.1 : Make sure mwrandom is even more random
* 2.8.0 : Pandoc conversions expanded. See online documentation
* 2.7.2 : Changed submitting of Forms to a better viewable submit status. Introducing --ff-overlay-bg, --ff-spinner-base, --ff-spinner-color-1 and --ff-spinner-color-2 css variables to control colors.
* 2.7.1 : Added: action=FlexFormOpen&ffAction=canUserBeCreated&additionalData=Harry (example) to check if a user can exist. Added use_mediawiki_mail_settings config setting.
* 2.7.0 : Fixed Pandoc namespace issue. Rewrote Token SMW Ask query. Added Pandoc prefix and suffix options. Allowing to add prefix- or suffix text to a converted document before it is saved.
* 2.6.7 : Semantic Ask in tokens quick fix. Will be rewritten as a full API call in 2.7.x
* 2.6.6 : Tempex now supports select, checkboxes and radiobuttons.
* 2.6.5 : Update HTMLPurifier and move to composer. Added default user for internal api call.
* 2.6.4 : fix: A check at MW if a page title is usable was set to early.
* 2.6.3 : Changed Debug mode. Fixed leadingzero function. $output not defined fixed. Fix create range when it cannot be set. Have MW check page before it is created.
* 2.6.2 : Fixed deprecation messages
* 2.6.1 : Fixed messaging bug with persistent messages
* 2.6.0 : Added form tag : add-as-job. This will put any EDIT functions into jobs. Updated select2.js. Fixed https://github.com/Open-CSP/FlexForm/issues/77
* 2.5.0 : Maintenance script for syncing Wiki pages that have forms, for us with $config renderonlyapprovedforms and large wikis
* 2.4.3 : Double definition of JavaScript constants removed. console message removed.
* 2.4.2 : Better way of finding actual forms in a page
* 2.4.1 : Fix for select2 focus fields for jQuery bug
* 2.4.0 : Added option to choose which excel tabsheet needs converting
* 2.3.10 : Added additional rebuild data for edited or created page to set properties even if user is not allowed.
* 2.3.9 : Added honeypot when using recaptcha. Fixed an issue with single create and not using fields where noseo was not honored
* 2.3.8 : Added optgroup support for select
* 2.3.7 : Default to now parse every argument given to tokens and selects
* 2.3.6 : Added error message for input type is file where id is incorrect. FlexForm Secure JS changes.
* 2.3.5 : Fixed Tempex JS issue and parse messageonsuccess
* 2.3.4 : Fixed bug in create using next available option
* 2.3.3 : Composer update for PHPSpreadsheet to version 1.29.1
* 2.3.2 : Added new security checks for the Messaging functions
* 2.3.1 : _create with instances and JSON fix and i18n Fix from Pull request #47.
* 2.3.0 : To get consistency: Added parsing of value of allowtags and added required=required to select attribute.
* 2.2.21 : check mwreturn changes to take server port in host into account.
* 2.2.20 : Token bugfix
* 2.2.19 : changed token behaviour for allowsort, allowclear and allowtags. Backwards compatible.
* 2.2.18 : re-write of loading necessary JavaScript
* 2.2.17 : Bug fixes in file upload
* 2.2.15 : Allow for field substitution when using _createuser.
* 2.2.14 : Fix for finding templates on a page with spaces
* 2.2.12 : Fix for creating pages with ranges. Fix reCaptcha on multiple forms.
* 2.2.11 : Added reCaptcha Enterprise and Recaptcha v2 I'm not a Robot support
* 2.2.10 : Added recursive parsing of content to find templates and values.
* 2.2.9 : Added convert from xls/xlsx to JSON. Added slot support for conversions.
* 2.2.8 : Added some addition CSS to instances. Changed no-disable-on-submit to work per form
* 2.2.7 : Fixed no_submit_on_return and disabling submit button
* 2.2.6 : Changed some implementations for messaging and fixes
* 2.2.5 : Added persistent messages, a Messaging special page and update FlexForm per branch
* 2.2.4 : Input type=message now also if secure setting is false.
* 2.2.3 : Refresh SMW props changed and Debug options changed
* 2.2.2 : Deprecated showmessages https://www.open-csp.org/DevOps:Doc/FlexForm/2.0/Installation_of_FlexForm#Notification.2FMessages
* 2.2.1 : Removed HTML Special character on option fields.
* 2.2.0 : Added Messaging system
* 2.1.34 : Adjusted code to handle similar template names.
* 2.1.33 : Force update DeferredUpdates
* 2.1.32 : Tempex fields trimmed
* 2.1.31 : Fixed an issue where extension argument is empty. i18n update. ( https://github.com/Open-CSP/FlexForm/pull/35/commits )
* 2.1.30 : Fixed https://github.com/Open-CSP/FlexForm/issues/34.
* 2.1.29 : Next available namespace issue fix
* 2.1.28 : getWikitextForTransclusion double check for nulled content. Fix for instances and form fields arrays
* 2.1.27 : When using an unknown namespace when creating a page, use main namespace
* 2.1.25 : Check to see if a page has a form has been updated to make it only check relevant pages
* 2.1.24 : Instances with multiple tokens bug fixed.
* 2.1.23 : Edit config option to toggle null edits (forceNullEdit)
* 2.1.22 : Fixed: Ajax calls end routine handling; clean post values are now recursive
* 2.1.21 : Fixed error in instances
* 2.1.20 : Mail update using composer. Changed organization. Instances not using relaxed search.
* 2.1.19 : False positive check on secure forms. Added support for quoted json path keys.
* 2.1.18 : Show error with incorrect use of multiple _creates in one form. Added 2nd check for incomplete secure fields.
* 2.1.17 : Changed null edit to remove smwproperties refresh.
* 2.1.16 : Added timing information on debug
* 2.1.15 : Creating a page not using a template fix for array values
* 2.1.14 : Have tokens use the same required="required" options as normal input fields
* 2.1.13 : Added non predefined value to show up in token instances. Added valid JSON schema check.
* 2.1.12 : Added form permission argument
* 2.1.11 : Added tokens rendering to json schema
* 2.1.10 : Redirect issue fixed
* 2.1.9 : Added replacevariables parser options on semantic ask query
* 2.1.8 : Setting display title in a MCR slot fix
* 2.1.7 : Fixed Pandoc images name uploads. [Thanks to Bernhard Krabina!]
* 2.1.6 : Bug fix for canvas and signature uploads
* 2.1.5 : Fixed possible wrong smw query path ( thnx to @Bovine-collab ). This closes https://github.com/Open-CSP/FlexForm/pull/30. Also added array checks not being empty.
* 2.1.4 : Simplified phpList mailing ids
* 2.1.3 : Managed approved forms bug fixed
* 2.1.2 : Added a required field for the PHPList extension ( like a checkbox to allow to register ).
* 2.1.1 : Some changes to the extension handler and the PHPList extension to support localsetting configuration for an extension
* 2.1 : for details : https://wikibase-solutions.com/developer-logs/flexform-v2-1
* 2.0.12 : Use wfExpandUrl to accommodate for non-null ArticlePath settings
* 2.0.11 : Added loadscript config setting
* 2.0.10 : TinyMCE selector change.
* 2.0.9 : Added parsing of options and selected to Select and Token
* 2.0.8 : new way of rendering select and tokens without options
* 2.0.7 : fixed HTML argument custom
* 2.0.6 : autosave || to &&, Added autosave="none", see docs.
* 2.0.4 : Missing sortable on tokens
* 2.0.3 : Edit on page id 0 fix
* 2.0.2 : Minor tweaks to autosave buttons and the placing
* 2.0.0 : Added approved forms, -usercan- options and code optimization, wgCapitalLinks and many more
* 1.1.45 : Split wiki edit and create
* 1.1.44 : JSON Support for instances. Fixed nooverwrite on create page option.
* 1.1.43 : JSON Edit support. Dropped jQuery.UI dependency
* 1.1.42 : Instances and multiple _create json support
* 1.1.41 : Add copy and paste support form formats. _create json support finished. Tempex and Calc secure and with instances. reCaptcha changes
* 1.1.40 : _create json support
* 1.1.39 : Localhost redirect fix
* 1.1.38 : API next available warning removed
* 1.1.37 : Version bumb
* 1.1.36 : Secure calc added and resolve template fields
* 1.1.35 : Calc options added. Added Fix for wikis with different paths and urls
* 1.1.34 : file upload dropzone verbose fixes
* 1.1.33 : Added template support for file pages
* 1.1.32 : Seperated Git from Special page
* 1.1.31 : Version bump to git update
* 1.1.28 : autosave onintervalafterchange. Added admin git update feature.
* 1.1.27 : Survey module added. More on this later. Filter option for SMQ Queries added. noseo option for _create
* 1.1.26 : Rendering instances with default content will do a SMW Ask to get the Display property for a token using its value and Query.
* 1.1.25 : Instance default-content 2 token fix
* 1.1.24 : Fixed an issue where select2 tokens callbacks were initiated multiple times. Removed 1.12 J-UI dependency.
* 1.1.23 : Another instance update for tokens. Recent changes are now initiated.
* 1.1.22 : Instances and textarea fix
* 1.1.21 : Fixed Paragraph tag appearing in fieldset
* 1.1.20 : Fixed file upload preview and dropzone issues
* 1.1.19 : Added wscreate usefield like options. Fixed SMW query results being escaped
* 1.1.17 : Fixed autosave with Instances
* 1.1.16 : VE error message fix when nog VE loaded.
* 1.1.15 : Extended the hook to contain extension name.
* 1.1.14 : Create user email is now a system message. Added FFAfterFormHandling Hook.
* 1.1.13 : Added extension support
* 1.1.12 : Added entity decoding to mwreturn to support &-sign. Fixed multiple instances issue.
* 1.1.11 : SEO url's to file upload
* 1.1.10 : Added sortable tokens
* 1.1.9 : Addendum and SEO setting
* 1.1.8 : FileUpload fix
* 1.1.7 : Add HTML screenshot upload (canvas)
* 1.1.6 : reCaptcha fixed. Rdy to test. https://github.com/WikibaseSolutions/FlexForm/issues/8
* 1.1.5 : Fixed slot creation bug
* 1.1.4 : Instances changes
* 1.1.3 : Added frame parsing for tokens. Form validation was set to input field validations.. Fixed!
* 1.1.2 : Fixed no submit on enter per form. Security checksum changes.
* 1.1.1 : Added support for anonymous users
* 1.1.0 : Email bot api support, create user support, various fixes after refactoring. Added security options.
* 1.0.0 : Release
* 1.0.0 Release Candidate 6 : CreateUser, extensions support
* 1.0.0 Release Candidate 5 : leadingZero With Multiple Creates
* 1.0.0 Release Candidate 4 : id regex validation changed to allow just HTML5
* 1.0.0 Release Candidate 3 : File upload naming convention changed
* 1.0.0 Release Candidate 2 : smwquery result fix
* 1.0.0 Release Candidate 1 : id fixes on create
* 1.0.0 Beta 10: instances and security changes
* 1.0.0 Beta 8: resource loading changed in regards to working with slots.
* 1.0.0 Beta 3: More clean-up render Select fixed and show-on-select fix.
* 1.0.0 Beta 2: More clean-up and added GET action. Added hidden css class.
* 1.0.0 Beta 1: Initial first public release
