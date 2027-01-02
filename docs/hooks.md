# Hooks in HitCounters

HitCounters does not provide hooks for other extensions to consume. It
consumes the following MediaWiki/extension hooks. Hook names and argument
lists are part of the extension registration contract.

| Hook | Handler method | Handler class | Notes |
| --- | --- | --- | --- |
| `SpecialStatsAddExtra` | `onSpecialStatsAddExtra` | `HitCounters\HookHandler` | Adds view statistics and most-viewed pages |
| `LoadExtensionSchemaUpdates` | `onLoadExtensionSchemaUpdates` | `HitCounters\SchemaHookHandler` | Registers `HCUpdater` schema updates; stateless because the hook does not allow service injection |
| `GetMagicVariableIDs` | `onGetMagicVariableIDs` | `HitCounters\HookHandler` | Adds `numberofviews`, `numberofpageviews` |
| `ParserGetVariableValueSwitch` | `onParserGetVariableValueSwitch` | `HitCounters\HookHandler` | Resolves `{{NUMBEROFVIEWS}}`, `{{NUMBEROFPAGEVIEWS}}` |
| `ParserFirstCallInit` | `onParserFirstCallInit` | `HitCounters\HookHandler` | Registers parser function hooks with `SFH_OBJECT_ARGS` |
| `PageViewUpdates` | `onPageViewUpdates` | `HitCounters\HookHandler` | Queues `ViewCountUpdate` for eligible views |
| `SkinAddFooterLinks` | `onSkinAddFooterLinks` | `HitCounters\HookHandler` | Adds the `viewcount` footer item |
| `AbuseFilter-builder` | `onAbuseFilter_builder` | `HitCounters\HookHandler` | Adds page/moved view variables |
| `AbuseFilter-deprecatedVariables` | `onAbuseFilter_deprecatedVariables` | `HitCounters\HookHandler` | Maps legacy `article_views` |
| `AbuseFilter-generateTitleVars` | `onAbuseFilter_generateTitleVars` | `HitCounters\HookHandler` | Lazily loads target-title view counts |
| `AbuseFilter-computeVariable` | `onAbuseFilter_computeVariable` | `HitCounters\HookHandler` | Computes `page-views`/`article-views` |

Handlers are registered in `extension.json` through `HookHandlers` and
instantiated by MediaWiki's `ObjectFactory` with the listed service
dependencies, except `LoadExtensionSchemaUpdates`, whose hook does not allow
service injection and therefore uses the stateless `SchemaHookHandler`.
