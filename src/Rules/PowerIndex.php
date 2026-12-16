<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;

/**
 * Read JCB's literal loader maps and class declarations. Paths are only keys in
 * a package-local index. No value extracted from source is opened as a file.
 *
 * @internal
 */
final class PowerIndex extends NodeVisitorAbstract
{
    public const RULES = ['jcb.power.unresolved', 'jcb.power.namespace', 'jcb.power.missing'];

    private array $findings = [];
    private array $maps = [];
    private array $references = [];
    private array $declarations = [];
    private string $owner;
    private string $file;

    public function inspect(array $nodes, string $owner, string $file): void
    {
        $this->owner = $owner;
        $this->file = $file;
        (new NodeTraverser(new NameResolver(), $this))->traverse($nodes);
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Name && preg_match('/^(?:Super|Joomla)___[A-Za-z0-9_]+___Power$/D', $node->getLast())) {
            $this->findings[] = [
                'rule' => 'jcb.power.unresolved',
                'severity' => 'error',
                'file' => $this->file,
                'line' => $node->getStartLine(),
                'message' => 'A JCB Power reference remains in executable PHP. Rebuild with its Power available.',
            ];
        }

        if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable
            && $node->var->name === 'search' && $node->expr instanceof Expr\Array_) {
            $this->loader($node->expr);
        }

        if ($node instanceof Stmt\ClassLike && isset($node->namespacedName)) {
            $this->declareClass($node->namespacedName->toString(), $node->getStartLine());
        }

        if ($node instanceof Expr\New_ || $node instanceof Expr\StaticCall || $node instanceof Expr\StaticPropertyFetch) {
            $this->reference($node->class);
        } elseif ($node instanceof Stmt\Class_) {
            $this->reference($node->extends);
            foreach ($node->implements as $name) {
                $this->reference($name);
            }
        } elseif ($node instanceof Stmt\TraitUse) {
            foreach ($node->traits as $name) {
                $this->reference($name);
            }
        }

        return null;
    }

    private function reference(?Node $name): void
    {
        if ($name instanceof Name\FullyQualified) {
            $this->references[$this->owner][$name->toString()] ??= [$this->file, $name->getStartLine()];
        }
    }

    private function loader(Expr\Array_ $array): void
    {
        foreach ($array->items as $item) {
            if (!$item->key instanceof Node\Scalar\String_ || !$item->value instanceof Node\Scalar\String_) {
                continue;
            }

            $base = trim($item->key->value, '/');
            $prefix = trim($item->value->value, '\\');
            $defaultTree = preg_match('~^libraries/(?:jcb_powers|vendor_jcb)/[^/]+$~D', $base);
            if ($prefix !== '' && str_contains($base, '/')
                && ($defaultTree || basename($base) === str_replace('\\', '.', $prefix))) {
                $this->maps[$this->owner][$prefix] = $base;
            }
        }
    }

    private function declareClass(string $class, int $line): void
    {
        $local = $this->owner === '' ? $this->file : substr($this->file, strlen($this->owner) + 1);
        if (!str_contains($local, '/src/')) {
            return;
        }

        [$base, $relative] = explode('/src/', $local, 2);
        $this->declarations[$this->owner][$base][$relative][$class] = [$this->file, $line];
        // Older packages may register the default Power tree outside this extension.
        if (preg_match('~^libraries/(?:jcb_powers|vendor_jcb)/([^/]+)$~D', $base, $match)) {
            $this->maps[$this->owner][str_replace('.', '\\', $match[1])] ??= $base;
        }
    }

    public function generators(): array
    {
        return array_fill_keys(array_keys($this->maps), 'jcb');
    }

    /** Resolve only after the entire package has been indexed, regardless of file order. */
    public function findings(): array
    {
        $findings = $this->findings;
        foreach ($this->maps as $owner => $mappings) {
            foreach ($mappings as $prefix => $base) {
                foreach ($this->declarations[$owner][$base] ?? [] as $relative => $classes) {
                    $expected = $prefix . '\\' . str_replace('/', '\\', substr($relative, 0, -4));
                    if (!isset($classes[$expected]) && str_ends_with($relative, '.php')) {
                        [$file, $line] = reset($classes);
                        $findings[] = [
                            'rule' => 'jcb.power.namespace',
                            'severity' => 'error',
                            'file' => $file,
                            'line' => $line,
                            'message' => "The Power loader expects $expected in this file.",
                        ];
                    }
                }
            }

            foreach ($this->references[$owner] ?? [] as $class => [$file, $line]) {
                // Use the most specific mapped namespace. External libraries may be supplied by Joomla.
                $prefix = $class;
                while (($pos = strrpos($prefix, '\\')) !== false) {
                    $prefix = substr($prefix, 0, $pos);
                    if (!isset($mappings[$prefix])) {
                        continue;
                    }
                    $bundled = $this->declarations[$owner][$mappings[$prefix]] ?? [];
                    $relative = str_replace('\\', '/', substr($class, $pos + 1)) . '.php';
                    if ($bundled && !isset($bundled[$relative])) {
                        $findings[] = [
                            'rule' => 'jcb.power.missing',
                            'severity' => 'warning',
                            'file' => $file,
                            'line' => $line,
                            'message' => "No bundled Power file for $class. Check external dependencies.",
                        ];
                    }
                    break;
                }
            }
        }

        return $findings;
    }
}
