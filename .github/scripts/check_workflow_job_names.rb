#!/usr/bin/env ruby
# frozen_string_literal: true

# Every workflow job needs a unique name in the form '<Area>: <verb> <object>'.
# Rulesets match a required check by the job name only, so a name that two
# jobs share is ambiguous.

require 'yaml'

ROOT = File.expand_path('../..', __dir__)
AREAS = %w[Backend Client Firmware Mobile Website E2E Repo].freeze
PATTERN = /\A(#{AREAS.join('|')}): [a-z]/
RULE = "Use '<Area>: <verb> <object>' in sentence case, for example 'Mobile: build Android'. " \
       "Areas: #{AREAS.join(', ')}."

errors = []
first_use = {}

Dir[File.join(ROOT, '.github', 'workflows', '*.{yml,yaml}')].sort.each do |file|
  workflow = YAML.safe_load(File.read(file), aliases: true)
  workflow.fetch('jobs', {}).each do |id, job|
    name = job['name']&.to_s
    where = "#{File.basename(file)}: job '#{id}'"

    if name.nil?
      errors << "#{where} has no name. #{RULE}"
    elsif !name.match?(PATTERN)
      errors << "#{where} has the name '#{name}'. #{RULE}"
    elsif first_use.key?(name)
      errors << "#{where} has the name '#{name}', which #{first_use[name]} already uses. Each job needs its own name."
    end

    first_use[name] ||= where unless name.nil?
  end
end

abort(errors.join("\n")) unless errors.empty?
puts 'Workflow job names are valid.'
