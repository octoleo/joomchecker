# Additional checks

The `recommended` and `strict` profiles add PHP syntax and web asset checks to the Joomla checks. The `jcb` profile adds the Power and placeholder checks below. The `custom` profile starts with all these checks and applies the requested rule overrides.

## Joomla extensions

- **`octoleo.php.syntax`** reports a PHP parser error with its file and line. PHP, PHTML, PHP5 and INC files are parsed as source, without installing the extension or running its code. The target PHP version guides the parser. Passing this rule does not guarantee compatibility with every runtime feature or dependency.
- **`octoleo.asset.manifest`** checks each `joomla.asset.json` for valid JSON, an assets array and entries with a name and type. Duplicate name and type pairs within a registry are warnings. A script and a style can share a name.

A source file larger than 4 MiB or an unreadable source makes the additional analysis incomplete. The report identifies the file. This limits memory spent building syntax trees.

## Joomla Component Builder

A JCB generator comment, a generated loader or a known Power tree can identify a JCB build. This is a hint about its origin. JoomChecker runs the same baseline checks regardless of generator, and the JCB profile runs its additional checks even when the package has no generator banner.

- **`jcb.power.unresolved`** reports unresolved `Super___…___Power` and `Joomla___…___Power` names in PHP as errors. Strings and comments containing those names are ignored.
- **`jcb.placeholder`** warns about known compiler keys such as `###COMPONENT###` or `[[[Component]]]` left in extension manifests, quoted PHP strings or raw hash placeholders. Check the source in JCB and recompile. In the builder's guarded compiler templates, JoomChecker parses the PHP guard before the `###BOM###` marker. The remaining source only becomes a complete PHP file during compilation.
- **`jcb.power.namespace`** reports an error when a shipped Power class, interface, enum or trait has a different fully qualified name from the one expected by the loader. For example, `libraries/jcb_powers/Example.Tools/src/Text/Filter.php` should declare `Example\Tools\Text\Filter`.
- **`jcb.power.missing`** warns when PHP uses a class under a bundled Power namespace but no corresponding class file is found. Check for a missing import, an omitted Power or an external dependency. The report points to the first use in lexical file order. A loader mapping without any bundled declarations may refer to an external library and is left alone.

Power analysis follows [JCB's generated loader](https://github.com/joomengine/Joomla-Component-Builder/blob/6.x/libraries/vendor_jcb/VDM.Joomla/src/Componentbuilder/Compiler/Power/Autoloader.php#L249-L317). It reads literal `$search` maps and recognises the `libraries/jcb_powers` and `libraries/vendor_jcb` layouts. It resolves imports separately for each installation member, then checks direct instantiation, class inheritance, implemented interfaces, trait use, static methods and static property access. Dynamic class names and runtime registrations remain outside this check.

## Example policy

For a project that supplies some Powers externally, keep missing files visible as notices while requiring the build to resolve all compiler placeholders.

```json
{
  "profile": "custom",
  "rules": {
    "jcb.power.missing": "notice",
    "jcb.placeholder": "error"
  }
}
```
