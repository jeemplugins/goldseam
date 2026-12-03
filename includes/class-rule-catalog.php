<?php
/**
 * Turns rule codes into plain-language titles, severities and explanations.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

defined( 'ABSPATH' ) || exit;

/**
 * Rule catalog.
 *
 * Severity: critical, high, medium, low.
 * Category: security, error, structure, standards.
 * Fix type: format (formatting only, behaviour cannot change), rewrite (code changes, a person
 * must review the change) or manual (needs a decision only the site owner can make).
 */
final class Rule_Catalog {

	const SEVERITIES = array( 'critical', 'high', 'medium', 'low' );

	/**
	 * Score penalty per open rule group.
	 *
	 * @var array<string,int>
	 */
	const WEIGHTS = array(
		'critical' => 15,
		'high'     => 8,
		'medium'   => 3,
		'low'      => 1,
	);

	/**
	 * Known rules and rule families. Longest matching key wins.
	 *
	 * @return array<string,array{0:string,1:string,2:string,3:string,4:string}> title, severity, category, fix type, why.
	 */
	private static function entries() {
		static $entries = null;
		if ( null !== $entries ) {
			return $entries;
		}

		$format_why = __( 'Formatting that differs from the WordPress Coding Standards. It does not affect visitors, but consistent code is easier to review and maintain.', 'goldseam' );

		$entries = array(
			// Security: PHP.
			'WordPress.DB.PreparedSQL'                     => array( __( 'Database query built from unprepared values', 'goldseam' ), 'critical', 'security', 'rewrite', __( 'Values are pasted straight into SQL. If any of them can come from a visitor, they can rewrite the query and read or change your database (SQL injection). Pass values through $wpdb->prepare().', 'goldseam' ) ),
			'WordPress.DB.PreparedSQLPlaceholders'         => array( __( 'Prepared query uses placeholders incorrectly', 'goldseam' ), 'high', 'security', 'rewrite', __( 'The placeholders in $wpdb->prepare() do not match the values passed, so the query may not be protected the way it looks.', 'goldseam' ) ),
			'WordPress.Security.EscapeOutput'              => array( __( 'Output printed without escaping', 'goldseam' ), 'medium', 'security', 'rewrite', __( 'A value is printed into the page without an escaping function on the same line. If it can ever contain markup from a visitor or a compromised account, that markup runs in your visitors\' browsers (cross-site scripting). Many of these values were escaped earlier, which the scanner cannot see, so check each place. WordPress practice is to escape late, at the point of output, with esc_html(), esc_attr(), esc_url() or wp_kses_post().', 'goldseam' ) ),
			'WordPress.Security.NonceVerification'         => array( __( 'Request processed without a nonce check', 'goldseam' ), 'high', 'security', 'rewrite', __( 'Form or URL data is acted on without checking a nonce. Another site can trick a logged-in admin\'s browser into sending the request (cross-site request forgery).', 'goldseam' ) ),
			'WordPress.Security.ValidatedSanitizedInput'   => array( __( 'Request data used without validating or sanitizing', 'goldseam' ), 'medium', 'security', 'rewrite', __( 'Values from $_GET, $_POST, $_COOKIE or $_SERVER are used without checking they exist and cleaning them. Use isset(), wp_unslash() and a sanitize_*() function.', 'goldseam' ) ),
			'WordPress.Security.SafeRedirect'              => array( __( 'Redirect target is not restricted', 'goldseam' ), 'medium', 'security', 'rewrite', __( 'wp_redirect() can send visitors to any site. If the target can be influenced, attackers can use your domain in phishing links. Use wp_safe_redirect().', 'goldseam' ) ),
			'WordPress.PHP.DiscouragedPHPFunctions.system_calls' => array( __( 'Runs shell commands on the server', 'goldseam' ), 'high', 'security', 'manual', __( 'A theme has no reason to run server commands. If this was not added on purpose, treat the file as suspicious and compare it with a clean copy.', 'goldseam' ) ),
			'WordPress.PHP.DiscouragedPHPFunctions.obfuscation' => array( __( 'Encoding functions that are often used to hide code', 'goldseam' ), 'medium', 'security', 'manual', __( 'base64_decode(), str_rot13() and similar functions have honest uses, but hacked and nulled themes use them to hide malicious code. Check what is being decoded.', 'goldseam' ) ),
			'WordPress.PHP.DiscouragedPHPFunctions.serialize' => array( __( 'PHP serialization used', 'goldseam' ), 'medium', 'security', 'rewrite', __( 'unserialize() on data that can be influenced lets attackers create PHP objects (object injection). Prefer JSON.', 'goldseam' ) ),
			'WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration' => array( __( 'Changes PHP settings at runtime', 'goldseam' ), 'low', 'structure', 'manual', __( 'Changing PHP configuration from a theme affects every plugin on the site and can hide errors.', 'goldseam' ) ),
			'WordPress.PHP.DiscouragedPHPFunctions.urlencode' => array( __( 'urlencode() where rawurlencode() is expected', 'goldseam' ), 'low', 'standards', 'rewrite', __( 'urlencode() encodes spaces differently from what URLs expect.', 'goldseam' ) ),
			'Squiz.PHP.Eval'                               => array( __( 'eval() runs text as code', 'goldseam' ), 'high', 'security', 'manual', __( 'eval() executes any string as PHP. A theme never needs it, and it is a common sign of injected code.', 'goldseam' ) ),
			'WordPress.WP.Capabilities'                    => array( __( 'Permission check uses a role or an unknown capability', 'goldseam' ), 'medium', 'security', 'rewrite', __( 'current_user_can() should check a capability such as edit_posts, not a role name. Role checks break on sites with custom roles and can let the wrong users in.', 'goldseam' ) ),
			'WordPress.PHP.DevelopmentFunctions'           => array( __( 'Debug code left in', 'goldseam' ), 'medium', 'security', 'rewrite', __( 'var_dump(), print_r(), error_log() and similar calls can print internal data to visitors or fill logs.', 'goldseam' ) ),

			// Errors.
			'WordPress.WP.GlobalVariablesOverride'         => array( __( 'Overwrites a WordPress global variable', 'goldseam' ), 'medium', 'error', 'rewrite', __( 'Assigning to globals such as $post or $wp_query breaks plugins and later template code in ways that are hard to trace.', 'goldseam' ) ),
			'WordPress.WP.DeprecatedFunctions'             => array( __( 'Uses deprecated WordPress functions', 'goldseam' ), 'medium', 'error', 'rewrite', __( 'These functions are scheduled for removal. They log notices today and may stop working in a future WordPress release.', 'goldseam' ) ),
			'WordPress.WP.DeprecatedClasses'               => array( __( 'Uses deprecated WordPress classes', 'goldseam' ), 'medium', 'error', 'rewrite', __( 'These classes are scheduled for removal from WordPress.', 'goldseam' ) ),
			'WordPress.WP.DeprecatedParameters'            => array( __( 'Passes deprecated function parameters', 'goldseam' ), 'low', 'error', 'rewrite', __( 'WordPress ignores these parameters or will stop accepting them.', 'goldseam' ) ),
			'WordPress.WP.DeprecatedParameterValues'       => array( __( 'Passes deprecated parameter values', 'goldseam' ), 'low', 'error', 'rewrite', __( 'WordPress no longer supports these values.', 'goldseam' ) ),
			'Generic.PHP.DeprecatedFunctions'              => array( __( 'Uses deprecated PHP functions', 'goldseam' ), 'medium', 'error', 'rewrite', __( 'PHP will remove these functions. When it does, the line causes a fatal error.', 'goldseam' ) ),
			'Generic.Classes.DuplicateClassName'           => array( __( 'Same class name declared twice', 'goldseam' ), 'high', 'error', 'manual', __( 'Declaring a class that already exists causes a fatal error.', 'goldseam' ) ),
			'Squiz.PHP.NonExecutableCode'                  => array( __( 'Code that can never run', 'goldseam' ), 'low', 'error', 'manual', __( 'This code comes after a return, exit or similar, so it never runs. It may hide a logic mistake.', 'goldseam' ) ),
			'Universal.Arrays.DuplicateArrayKey'           => array( __( 'Duplicate array key', 'goldseam' ), 'medium', 'error', 'manual', __( 'The same key appears twice, so the first value is silently thrown away.', 'goldseam' ) ),
			'WordPress.PHP.StrictInArray'                  => array( __( 'in_array() without strict comparison', 'goldseam' ), 'low', 'error', 'rewrite', __( 'Loose comparison treats "1abc" and 1 as equal, which can let unexpected values through checks.', 'goldseam' ) ),
			'Universal.Operators.StrictComparisons'        => array( __( 'PHP uses == or != instead of === or !==', 'goldseam' ), 'low', 'error', 'rewrite', __( 'Loose comparisons convert types first and can match values you did not intend.', 'goldseam' ) ),

			// Structure.
			'WordPress.WP.EnqueuedResources'               => array( __( 'Scripts or styles hardcoded instead of enqueued', 'goldseam' ), 'medium', 'structure', 'rewrite', __( 'Hardcoded <script> and <link> tags load libraries twice, cannot be optimised by caching plugins, and break when a plugin needs the same file. Use wp_enqueue_script() and wp_enqueue_style().', 'goldseam' ) ),
			'WordPress.WP.EnqueuedResourceParameters'      => array( __( 'Enqueued file without a version', 'goldseam' ), 'low', 'structure', 'rewrite', __( 'Without a version, visitors keep an old cached copy after you update the file.', 'goldseam' ) ),
			'WordPress.WP.DiscouragedFunctions'            => array( __( 'Uses a discouraged WordPress function', 'goldseam' ), 'medium', 'structure', 'rewrite', __( 'query_posts() and similar functions replace the main query, which breaks pagination and conditional tags. Use WP_Query or the pre_get_posts hook.', 'goldseam' ) ),
			'WordPress.WP.DiscouragedConstants'            => array( __( 'Uses a discouraged WordPress constant', 'goldseam' ), 'low', 'structure', 'rewrite', __( 'Constants such as STYLESHEETPATH are deprecated in favour of functions.', 'goldseam' ) ),
			'WordPress.WP.AlternativeFunctions'            => array( __( 'PHP function where WordPress has a safer one', 'goldseam' ), 'low', 'standards', 'rewrite', __( 'WordPress provides wrappers (wp_remote_get(), wp_json_encode(), wp_parse_url() and others) that handle hosting differences and edge cases.', 'goldseam' ) ),
			'WordPress.NamingConventions.PrefixAllGlobals' => array( __( 'Global names without the theme prefix', 'goldseam' ), 'medium', 'structure', 'rewrite', __( 'Functions, classes, hooks and globals without a unique prefix can collide with a plugin and cause a fatal error.', 'goldseam' ) ),
			'WordPress.DB.DirectDatabaseQuery'             => array( __( 'Direct database query', 'goldseam' ), 'low', 'structure', 'manual', __( 'Querying the database directly skips WordPress caching. Use WordPress functions where one exists, or cache the result.', 'goldseam' ) ),
			'WordPress.DB.SlowDBQuery'                     => array( __( 'Potentially slow database query', 'goldseam' ), 'low', 'structure', 'manual', __( 'Meta and taxonomy queries get slow on large sites.', 'goldseam' ) ),
			'WordPress.WP.PostsPerPage'                    => array( __( 'Very large or unlimited posts_per_page', 'goldseam' ), 'low', 'structure', 'manual', __( 'Loading every post at once slows the page and can exhaust memory as the site grows.', 'goldseam' ) ),
			'WordPress.PHP.NoSilencedErrors'               => array( __( 'Errors hidden with @', 'goldseam' ), 'low', 'structure', 'rewrite', __( 'The @ operator hides errors that would tell you something is wrong.', 'goldseam' ) ),
			'WordPress.PHP.IniSet'                         => array( __( 'Changes PHP settings with ini_set()', 'goldseam' ), 'low', 'structure', 'manual', __( 'Changing PHP configuration from a theme affects the whole site.', 'goldseam' ) ),
			'Generic.Metrics.CyclomaticComplexity'         => array( __( 'Function is too complex', 'goldseam' ), 'medium', 'structure', 'manual', __( 'So many branches that the function is hard to test and easy to break when it changes. Split it into smaller functions.', 'goldseam' ) ),
			'Generic.Metrics.NestingLevel'                 => array( __( 'Code nested too deeply', 'goldseam' ), 'low', 'structure', 'manual', __( 'Deeply nested conditions and loops are hard to follow. Return early or extract helper functions.', 'goldseam' ) ),
			'Generic.CodeAnalysis.EmptyStatement'          => array( __( 'Empty code block', 'goldseam' ), 'low', 'structure', 'manual', __( 'An empty if, loop or catch block often means unfinished code or a swallowed error.', 'goldseam' ) ),
			'Generic.CodeAnalysis.UnusedFunctionParameter' => array( __( 'Unused function parameter', 'goldseam' ), 'low', 'structure', 'manual', __( 'A parameter that is never used can point to a mistake. For hook callbacks it is usually harmless.', 'goldseam' ) ),
			'Generic.CodeAnalysis.UnconditionalIfStatement' => array( __( 'If statement that is always true or false', 'goldseam' ), 'low', 'structure', 'manual', __( 'The condition never changes, so one branch is dead code.', 'goldseam' ) ),
			'Squiz.PHP.CommentedOutCode'                   => array( __( 'Commented-out code', 'goldseam' ), 'low', 'structure', 'manual', __( 'Old code left in comments makes files harder to read. Version control keeps the history.', 'goldseam' ) ),
			'Squiz.PHP.DisallowSizeFunctionsInLoops'       => array( __( 'count() inside a loop condition', 'goldseam' ), 'low', 'structure', 'rewrite', __( 'The size is recalculated on every pass. Store it in a variable before the loop.', 'goldseam' ) ),

			// Standards.
			'WordPress.WP.I18n'                            => array( __( 'Translation function problems', 'goldseam' ), 'low', 'standards', 'rewrite', __( 'Strings use the wrong text domain, variables or placeholders, so translations will not load or will break.', 'goldseam' ) ),
			'WordPress.PHP.YodaConditions'                 => array( __( 'Comparison not in Yoda style', 'goldseam' ), 'low', 'standards', 'rewrite', __( 'WordPress puts the constant on the left (true === $x) so that a mistyped = fails loudly instead of assigning.', 'goldseam' ) ),
			'WordPress.NamingConventions'                  => array( __( 'Names do not follow WordPress conventions', 'goldseam' ), 'low', 'standards', 'rewrite', __( 'WordPress uses lowercase names with underscores for functions, variables and hooks.', 'goldseam' ) ),

			// Formatting only: behaviour cannot change.
			'Generic.WhiteSpace.ScopeIndent'               => array( __( 'Indentation is inconsistent', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.WhiteSpace.DisallowSpaceIndent'       => array( __( 'PHP indented with spaces instead of tabs', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Universal.WhiteSpace.PrecisionAlignment'      => array( __( 'Stray spaces mixed into tab indentation', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'WordPress.WhiteSpace.ControlStructureSpacing' => array( __( 'Spacing around if, for and while', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'WordPress.WhiteSpace.OperatorSpacing'         => array( __( 'Spacing around operators', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'WordPress.WhiteSpace.CastStructureSpacing'    => array( __( 'Spacing around type casts', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'WordPress.WhiteSpace.ObjectOperatorSpacing'   => array( __( 'Spacing around -> and ::', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'PEAR.Functions.FunctionCallSignature'         => array( __( 'Function call layout', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.Functions.FunctionCallArgumentSpacing' => array( __( 'Spacing between function arguments', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.Functions.OpeningFunctionBraceKernighanRitchie' => array( __( 'Opening brace on the wrong line', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Squiz.Functions.MultiLineFunctionDeclaration' => array( __( 'Function declaration layout', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Squiz.Functions.FunctionDeclarationArgumentSpacing' => array( __( 'Spacing in function parameters', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Squiz.ControlStructures.ControlSignature'     => array( __( 'Layout of if, else and loop statements', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'WordPress.Arrays.ArrayDeclarationSpacing'     => array( __( 'Array layout', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'WordPress.Arrays.ArrayIndentation'            => array( __( 'Array indentation', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'WordPress.Arrays.MultipleStatementAlignment'  => array( __( 'Array arrows not aligned', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'WordPress.Arrays.CommaAfterArrayItem'         => array( __( 'Comma placement in arrays', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'NormalizedArrays.Arrays.CommaAfterLast'       => array( __( 'Trailing comma in multi-line arrays', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'NormalizedArrays.Arrays.ArrayBraceSpacing'    => array( __( 'Spacing inside array brackets', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.Formatting.MultipleStatementAlignment' => array( __( 'Assignments not aligned', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.Arrays.DisallowShortArraySyntax'      => array( __( 'Short array syntax [] instead of array()', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Universal.Arrays.DisallowShortArraySyntax'    => array( __( 'Short array syntax [] instead of array()', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Squiz.Strings.DoubleQuoteUsage'               => array( __( 'Double quotes where single quotes will do', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Squiz.WhiteSpace.SuperfluousWhitespace'       => array( __( 'Trailing whitespace', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.Files.EndFileNewline'                 => array( __( 'File does not end with a newline', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'PSR2.Files.EndFileNewline'                    => array( __( 'Extra blank lines at the end of the file', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.Files.LineEndings'                    => array( __( 'Windows line endings', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.PHP.LowerCaseConstant'                => array( __( 'true, false and null not in lowercase', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.PHP.LowerCaseKeyword'                 => array( __( 'PHP keywords not in lowercase', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Squiz.PHP.EmbeddedPhp'                        => array( __( 'Layout of PHP tags in templates', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'PEAR.Files.IncludingFile'                     => array( __( 'Layout of include and require', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Squiz.Commenting'                             => array( __( 'Comment formatting', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.Commenting'                           => array( __( 'Comment formatting', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Squiz.Strings.ConcatenationSpacing'           => array( __( 'Spacing around string concatenation', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.WhiteSpace.ArbitraryParenthesesSpacing' => array( __( 'Spacing inside parentheses', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Squiz.WhiteSpace.SemicolonSpacing'            => array( __( 'Space before a semicolon', 'goldseam' ), 'low', 'standards', 'format', $format_why ),
			'Generic.Formatting.SpaceAfterCast'            => array( __( 'Spacing after a type cast', 'goldseam' ), 'low', 'standards', 'format', $format_why ),

			// Behaviour-neutral rewrites and other common sniffs.
			'WordPress.PHP.RestrictedPHPFunctions'         => array( __( 'PHP function WordPress code must not use', 'goldseam' ), 'medium', 'standards', 'rewrite', __( 'WordPress forbids these functions in its own code. create_function() runs text as code, and date() ignores the site\'s time zone; use wp_date() or gmdate().', 'goldseam' ) ),
			'Generic.PHP.DisallowShortOpenTag'             => array( __( 'Short PHP open tag', 'goldseam' ), 'medium', 'error', 'format', __( 'Short open tags (<?) only work when the server enables them. On other servers the code is printed to the page instead of running.', 'goldseam' ) ),
			'Universal.Operators.DisallowShortTernary'     => array( __( 'Short ternary ?: used', 'goldseam' ), 'low', 'standards', 'rewrite', __( 'The WordPress standard spells out both branches of a ternary to keep conditions readable.', 'goldseam' ) ),
			'Generic.CodeAnalysis.AssignmentInCondition'   => array( __( 'Assignment inside a condition', 'goldseam' ), 'low', 'structure', 'manual', __( 'An = inside an if is often a mistyped ==. If it is deliberate, move the assignment out of the condition.', 'goldseam' ) ),
			'WordPress.CodeAnalysis.AssignmentInTernaryCondition' => array( __( 'Assignment inside a ternary condition', 'goldseam' ), 'low', 'structure', 'manual', __( 'An = inside a ternary condition is often a mistyped ==.', 'goldseam' ) ),
			'Squiz.Scope.MethodScope'                      => array( __( 'Method without public, protected or private', 'goldseam' ), 'low', 'standards', 'rewrite', __( 'Declaring visibility makes clear which methods other code may call.', 'goldseam' ) ),

			// Goldseam PHP rules.
			'Goldseam.PHP.SyntaxError'                     => array( __( 'PHP syntax error', 'goldseam' ), 'critical', 'error', 'manual', __( 'This file cannot be compiled. Any page that loads it shows a fatal error.', 'goldseam' ) ),
			'Goldseam.PHP.RemovedFunction'                 => array( __( 'Uses a function removed from PHP', 'goldseam' ), 'critical', 'error', 'rewrite', __( 'This function no longer exists in your server\'s PHP version. The line causes a fatal error as soon as it runs.', 'goldseam' ) ),
			'Goldseam.PHP.DeprecatedPhpFunction'           => array( __( 'Uses a function deprecated in PHP', 'goldseam' ), 'medium', 'error', 'rewrite', __( 'PHP has deprecated this function. It logs notices now and will be removed in a later PHP version.', 'goldseam' ) ),
			'Goldseam.Security.DynamicInclude'             => array( __( 'File to load chosen by request data', 'goldseam' ), 'critical', 'security', 'manual', __( 'A URL or form value decides which file is included. Attackers can point it at other files on the server (local file inclusion). Replace it with a fixed list of allowed names.', 'goldseam' ) ),
			'Goldseam.Security.ReflectedInput'             => array( __( 'Request data printed straight to the page', 'goldseam' ), 'high', 'security', 'rewrite', __( 'A value from the URL, a form or a cookie is printed without escaping. Anyone can craft a link that makes the page run their script in a visitor\'s browser (reflected cross-site scripting). Escape it with esc_html() or esc_attr().', 'goldseam' ) ),
			'Goldseam.Security.UnserializeInput'           => array( __( 'Request data passed to unserialize()', 'goldseam' ), 'critical', 'security', 'rewrite', __( 'unserialize() on visitor data lets attackers create PHP objects of their choosing (object injection), which can lead to code execution.', 'goldseam' ) ),
			'Goldseam.Security.EncodedEval'                => array( __( 'Hidden code: decoded text is executed', 'goldseam' ), 'critical', 'security', 'manual', __( 'Code is decoded and then run. This is the most common sign of a hacked or nulled theme. Compare the file with a clean copy from the theme author before doing anything else.', 'goldseam' ) ),
			'Goldseam.Security.AjaxPublicWrite'            => array( __( 'Visitors who are not logged in can change site data', 'goldseam' ), 'critical', 'security', 'rewrite', __( 'This handler is registered for logged-out visitors and writes to the database. Anyone on the internet can call it.', 'goldseam' ) ),
			'Goldseam.Security.AjaxNoCapability'           => array( __( 'AJAX or form handler without a permission check', 'goldseam' ), 'high', 'security', 'rewrite', __( 'Any logged-in user, including a subscriber, can call this handler and change site data (broken access control). Check current_user_can() first.', 'goldseam' ) ),
			'Goldseam.Security.AjaxNoNonce'                => array( __( 'AJAX or form handler without a nonce check', 'goldseam' ), 'high', 'security', 'rewrite', __( 'The handler does not verify a nonce, so another site can make a visitor\'s browser call it (cross-site request forgery). Use check_ajax_referer() or check_admin_referer().', 'goldseam' ) ),
			'Goldseam.Structure.LongFunction'              => array( __( 'Very long function', 'goldseam' ), 'low', 'structure', 'manual', __( 'Long functions do many things at once, which makes them hard to read, test and change safely.', 'goldseam' ) ),

			// CSS.
			'Goldseam.CSS.SyntaxError'                     => array( __( 'CSS syntax error', 'goldseam' ), 'medium', 'error', 'manual', __( 'Browsers drop the broken rule, and sometimes everything after it in the block, so some styles silently never apply.', 'goldseam' ) ),
			'Goldseam.CSS.DuplicateProperty'               => array( __( 'Same property set twice in one rule', 'goldseam' ), 'low', 'standards', 'format', __( 'The first declaration is dead weight. Only the last one applies.', 'goldseam' ) ),
			'Goldseam.CSS.ObsoletePrefix'                  => array( __( 'Vendor prefix no current browser needs', 'goldseam' ), 'low', 'standards', 'format', __( 'Every supported browser understands the unprefixed property. The prefixed copy only adds bytes.', 'goldseam' ) ),
			'Goldseam.CSS.HexFormat'                       => array( __( 'Hex colour not lowercase or not shortened', 'goldseam' ), 'low', 'standards', 'format', __( 'The WordPress CSS standard writes colours in lowercase and uses the short form where possible (#fff).', 'goldseam' ) ),
			'Goldseam.CSS.SpaceIndent'                     => array( __( 'CSS indented with spaces', 'goldseam' ), 'low', 'standards', 'format', __( 'The WordPress CSS standard indents with tabs.', 'goldseam' ) ),
			'Goldseam.CSS.ImportantOveruse'                => array( __( 'Heavy use of !important', 'goldseam' ), 'low', 'structure', 'manual', __( 'Many !important flags usually mean styles are fighting each other. Each one makes the next change harder.', 'goldseam' ) ),
			'Goldseam.CSS.ImportRule'                      => array( __( '@import delays page rendering', 'goldseam' ), 'medium', 'structure', 'rewrite', __( 'The browser cannot fetch an @import stylesheet until it has downloaded the first one, which slows the first paint. Enqueue the file instead.', 'goldseam' ) ),
			'Goldseam.CSS.EmptyRule'                       => array( __( 'Empty CSS rule', 'goldseam' ), 'low', 'standards', 'format', __( 'A selector with no declarations does nothing.', 'goldseam' ) ),

			// JavaScript.
			'Goldseam.JS.SyntaxError'                      => array( __( 'JavaScript syntax error', 'goldseam' ), 'high', 'error', 'manual', __( 'The browser refuses to run the whole file, so every feature in it is broken.', 'goldseam' ) ),
			'Goldseam.JS.UnsafeHtml'                       => array( __( 'Dynamic HTML written into the page', 'goldseam' ), 'medium', 'security', 'rewrite', __( 'innerHTML, outerHTML, insertAdjacentHTML and document.write turn text into live markup. If the text can contain anything from a visitor, it can run scripts (DOM-based XSS). Use textContent or build elements.', 'goldseam' ) ),
			'Goldseam.JS.JqueryHtml'                       => array( __( 'jQuery .html() with dynamic content', 'goldseam' ), 'low', 'security', 'rewrite', __( '.html() parses its argument as markup. Use .text() unless the value is trusted HTML.', 'goldseam' ) ),
			'Goldseam.JS.Eval'                             => array( __( 'JavaScript runs text as code', 'goldseam' ), 'high', 'security', 'rewrite', __( 'eval(), new Function() and string arguments to setTimeout or setInterval execute text as code.', 'goldseam' ) ),
			'Goldseam.JS.LooseEquality'                    => array( __( 'JavaScript uses == or != instead of === or !==', 'goldseam' ), 'low', 'standards', 'rewrite', __( 'The WordPress JavaScript standard requires === and !==, because loose comparison converts types first.', 'goldseam' ) ),
			'Goldseam.JS.Console'                          => array( __( 'console logging left in', 'goldseam' ), 'low', 'standards', 'rewrite', __( 'Debug output is shipped to every visitor.', 'goldseam' ) ),
			'Goldseam.JS.Debugger'                         => array( __( 'debugger statement left in', 'goldseam' ), 'medium', 'error', 'rewrite', __( 'Pauses the page for anyone with developer tools open.', 'goldseam' ) ),
			'Goldseam.JS.SpaceIndent'                      => array( __( 'JavaScript indented with spaces', 'goldseam' ), 'low', 'standards', 'format', __( 'The WordPress JavaScript standard indents with tabs.', 'goldseam' ) ),
		);

		return $entries;
	}

	/**
	 * Group key for a rule. PHPCS error codes are grouped by sniff, so one row covers every
	 * message a sniff produces.
	 *
	 * @param string $rule Full rule code.
	 * @return string
	 */
	public static function group_of( $rule ) {
		if ( 0 === strpos( $rule, 'Goldseam.' ) ) {
			return $rule;
		}

		$parts = explode( '.', $rule );
		$sniff = implode( '.', array_slice( $parts, 0, 3 ) );

		if ( 'WordPress.PHP.DiscouragedPHPFunctions' === $sniff && isset( $parts[3] ) ) {
			foreach ( array( 'system_calls', 'obfuscation', 'serialize', 'runtime_configuration', 'urlencode' ) as $sub ) {
				if ( 0 === strpos( $parts[3], $sub ) ) {
					return $sniff . '.' . $sub;
				}
			}
		}
		return $sniff;
	}

	/**
	 * Classify a raw finding.
	 *
	 * @param string $rule    Full rule code.
	 * @param string $type    error or warning.
	 * @param bool   $fixable Whether PHPCS can fix it without changing behaviour.
	 * @return array{group:string,title:string,severity:string,category:string,fix_type:string,why:string}
	 */
	public static function classify( $rule, $type = 'error', $fixable = false ) {
		$group = self::group_of( $rule );
		$entry = self::lookup( $group );

		if ( $entry ) {
			$severity = $entry[1];
			if ( 'warning' === $type && 0 !== strpos( $group, 'Goldseam.' ) ) {
				$severity = self::lower( $severity );
			}
			return array(
				'group'    => $group,
				'title'    => $entry[0],
				'severity' => $severity,
				'category' => $entry[2],
				'fix_type' => $entry[3],
				'why'      => $entry[4],
			);
		}

		return array(
			'group'    => $group,
			'title'    => self::humanize( $group ),
			'severity' => 'low',
			'category' => 'standards',
			'fix_type' => $fixable ? 'format' : 'rewrite',
			'why'      => $fixable
				? __( 'Formatting that differs from the WordPress Coding Standards. It does not affect visitors, but consistent code is easier to review and maintain.', 'goldseam' )
				: __( 'Code style that differs from the WordPress Coding Standards.', 'goldseam' ),
		);
	}

	/**
	 * Find the longest catalog key that the group starts with.
	 *
	 * @param string $group Group key.
	 * @return array|null
	 */
	private static function lookup( $group ) {
		$entries = self::entries();
		if ( isset( $entries[ $group ] ) ) {
			return $entries[ $group ];
		}
		$best = '';
		foreach ( array_keys( $entries ) as $key ) {
			if ( 0 === strpos( $group, $key . '.' ) && strlen( $key ) > strlen( $best ) ) {
				$best = $key;
			}
		}
		return '' === $best ? null : $entries[ $best ];
	}

	/**
	 * One step lower severity.
	 *
	 * @param string $severity Severity.
	 * @return string
	 */
	private static function lower( $severity ) {
		$map = array(
			'critical' => 'high',
			'high'     => 'medium',
			'medium'   => 'low',
			'low'      => 'low',
		);
		return $map[ $severity ];
	}

	/**
	 * Readable title from a sniff name: "Generic.WhiteSpace.ScopeIndent" becomes
	 * "Scope indent (Generic whitespace)".
	 *
	 * @param string $group Group key.
	 * @return string
	 */
	public static function humanize( $group ) {
		$parts = explode( '.', $group );
		$words = static function ( $text ) {
			return strtolower( trim( (string) preg_replace( '/(?<!^)([A-Z][a-z]|(?<=[a-z])[A-Z])/', ' $1', $text ) ) );
		};
		$name  = isset( $parts[2] ) ? ucfirst( $words( $parts[2] ) ) : $group;
		$scope = isset( $parts[1] ) ? $parts[0] . ' ' . $words( $parts[1] ) : '';
		return '' === $scope ? $name : sprintf( '%1$s (%2$s)', $name, $scope );
	}

	/**
	 * Score out of 100 from open groups. Low-severity findings can cost at most 10 points, so
	 * formatting noise cannot drown out real problems.
	 *
	 * @param array<int,array{severity:string}> $groups Open groups.
	 * @return int
	 */
	public static function score( array $groups ) {
		$penalty = 0;
		$low     = 0;
		foreach ( $groups as $group ) {
			if ( 'low' === $group['severity'] ) {
				++$low;
				continue;
			}
			$penalty += self::WEIGHTS[ $group['severity'] ];
		}
		$penalty += min( 10, $low );
		return (int) max( 0, 100 - $penalty );
	}
}
